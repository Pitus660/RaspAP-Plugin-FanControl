<?php

declare(strict_types=1);

namespace RaspAP\Plugins\FanControl;

use RaspAP\Auth\HTTPAuth;
use RaspAP\Plugins\PluginInterface;
use RaspAP\Tokens\CSRF;
use RaspAP\UI\Sidebar;

if (!interface_exists(PluginInterface::class)) {
    http_response_code(404);
    return;
}

final class FanControl implements PluginInterface
{
    private const ROUTE = 'plugin__FanControl';
    private const UPDATE = '/usr/local/libexec/raspap-fan-control-update';
    private const REPOSITORY = 'https://github.com/Pitus660/RaspAP-Plugin-FanControl';
    private const MANIFEST = 'https://raw.githubusercontent.com/Pitus660/RaspAP-Plugin-FanControl/main/manifest.json';

    public function initialize(Sidebar $sidebar): void
    {
        $sidebar->addItem('Fan Control', 'fas fa-fan', 'plugin__FanControl', 68);
    }

    public function handlePageAction(string $page): bool
    {
        if ($page !== '/plugin__FanControl') {
            return false;
        }
        $auth = RASPI_AUTH_ENABLED ? new HTTPAuth() : null;
        $canView = $auth !== null && $auth->isLogged();
        $canChange = $canView && !RASPI_MONITOR_ENABLED
            && (!method_exists($auth, 'isNonPrivileged') || !$auth->isNonPrivileged());
        $route = self::ROUTE;
        $repository = self::REPOSITORY;
        $tab = in_array($_GET['tab'] ?? '', ['settings', 'about'], true) ? $_GET['tab'] : 'control';
        $remote = $installed = null;
        $updaterReady = is_executable(self::UPDATE);
        $notice = null;
        $error = null;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!$canChange || !is_string($_POST['csrf_token'] ?? null) || !CSRF::verify()) {
                $error = 'This action is not authorized.';
            } else {
                try {
                    if ($tab === 'about' && ($_POST['operation'] ?? '') === 'update') {
                        [$code, $output] = self::execute(['/usr/bin/sudo', '-n', self::UPDATE]);
                        if ($code !== 0) {
                            throw new \RuntimeException(trim($output) ?: 'Update failed.');
                        }
                        $notice = trim($output) . ' Reload to use the installed version.';
                    } else {
                    $config = $this->formConfig($_POST);
                    $this->save($config);
                    $notice = 'Settings saved.';
                    }
                } catch (\RuntimeException $exception) {
                    $error = $exception->getMessage();
                }
            }
        }
        $config = $canView ? $this->readJson('/etc/raspap-fan-control/config.json') : [];
        $status = $canView ? $this->readJson('/run/raspap-fan-control/status.json') : [];
        if ($canView && $tab === 'about') {
            $installed = self::version((string) file_get_contents('/usr/local/share/raspap-fan-control/current/manifest.json'));
            [$code, $manifest] = self::execute(['/usr/bin/curl', '--disable', '--proto', '=https',
                '--fail', '--silent', '--max-time', '4', '--max-filesize', '32768', self::MANIFEST]);
            $remote = $code === 0 ? self::version($manifest) : null;
        }
        echo $this->renderTemplate('main', compact('route', 'repository', 'tab', 'installed', 'remote', 'updaterReady', 'canView', 'canChange', 'config', 'status', 'notice', 'error'));
        return true;
    }

    private function readJson(string $path): array
    {
        $data = @file_get_contents($path);
        $decoded = $data === false ? null : json_decode($data, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function formConfig(array $form): array
    {
        $integer = static function (string $key, int $min, int $max) use ($form): int {
            $value = $form[$key] ?? null;
            if (!is_string($value) || !preg_match('/\A[0-9]{1,3}\z/', $value)
                || (int) $value < $min || (int) $value > $max) {
                throw new \RuntimeException('Invalid value for ' . $key . '.');
            }
            return (int) $value;
        };
        $mode = $form['mode'] ?? '';
        if (!in_array($mode, ['auto', 'manual'], true)) {
            throw new \RuntimeException('Invalid mode.');
        }
        foreach (['night_start', 'night_end'] as $key) {
            if (!is_string($form[$key] ?? null) || !preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $form[$key])) {
                throw new \RuntimeException('Invalid schedule.');
            }
        }
        if (isset($form['night_enabled']) && $form['night_start'] === $form['night_end']) {
            throw new \RuntimeException('Choose different start and end times.');
        }
        $points = [];
        for ($i = 0; $i < 4; $i++) {
            $points[] = ['temp' => $integer('temp' . $i, 25, 85), 'duty' => $integer('duty' . $i, 0, 100)];
            if ($i > 0 && ($points[$i]['temp'] <= $points[$i - 1]['temp']
                || $points[$i]['duty'] < $points[$i - 1]['duty'])) {
                throw new \RuntimeException('Curve temperatures must increase and PWM must not decrease.');
            }
        }
        return [
            'gpio' => $integer('gpio', 2, 27), 'mode' => $mode, 'manual_duty' => $integer('manual_duty', 0, 100),
            'points' => $points, 'night_enabled' => isset($form['night_enabled']),
            'night_start' => $form['night_start'], 'night_end' => $form['night_end'],
            'safety_temp' => $integer('safety_temp', 45, 80),
        ];
    }

    private function save(array $config): void
    {
        $process = @proc_open(['/usr/bin/sudo', '-n', '/usr/local/libexec/raspap-fan-control-save'], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
        ], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('The host installer is required.');
        }
        fwrite($pipes[0], json_encode($config, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            throw new \RuntimeException('Could not save settings. Check the host installation and permissions.');
        }
    }

    public function renderTemplate(string $templateName, array $__data = []): string
    {
        if ($templateName !== 'main') {
            return '';
        }
        extract($__data, EXTR_SKIP);
        ob_start();
        require __DIR__ . '/templates/main.php';
        return ob_get_clean();
    }
    private static function execute(array $command): array
    {
        if (!function_exists('proc_open')) {
            return [1, 'PHP proc_open is unavailable.'];
        }
        $out = null;
        $process = @proc_open($command, [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1],
        ], $out);
        if (!is_resource($process)) {
            return [1, 'Could not start the host command.'];
        }
        $output = stream_get_contents($out[1]);
        fclose($out[1]);
        return [proc_close($process), (string) $output];
    }

    private static function version(string $manifest): ?string
    {
        $version = json_decode($manifest, true)['version'] ?? null;
        return is_string($version) && preg_match('/\Av?(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\z/', $version)
            ? ltrim($version, 'v') : null;
    }
}
