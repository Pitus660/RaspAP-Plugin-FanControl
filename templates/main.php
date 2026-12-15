<?php

use RaspAP\Tokens\CSRF;

if (!isset($route, $tab, $canView, $canChange)) {
    http_response_code(404);
    return;
}
$url = static fn (string $name): string => $route . '?tab=' . $name;
$tabNames = ['control' => 'Control', 'settings' => 'Settings', 'about' => 'About'];
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$defaults = [
    'gpio' => 14, 'mode' => 'auto', 'manual_duty' => 60,
    'points' => [['temp' => 40, 'duty' => 0], ['temp' => 50, 'duty' => 40],
        ['temp' => 60, 'duty' => 70], ['temp' => 70, 'duty' => 100]],
    'night_enabled' => false, 'night_start' => '23:00', 'night_end' => '08:00', 'safety_temp' => 65,
];
$settings = array_replace($defaults, $config);
?>
<section class="card shadow" aria-labelledby="fan-control-title">
  <div class="card-header page-card-header">
    <h1 class="h5 mb-0" id="fan-control-title"><i class="fas fa-fan me-2" aria-hidden="true"></i>Fan Control</h1>
  </div>
  <div class="card-body">
    <?php if (!$canView): ?>
      <p>Sign in with RaspAP authentication enabled to use Fan Control.</p>
    <?php else: ?>
      <nav class="nav nav-tabs mb-3" aria-label="Fan Control">
        <?php foreach ($tabNames as $name => $label): ?>
          <a class="nav-link<?= $tab === $name ? ' active' : '' ?>"<?= $tab === $name ? ' aria-current="page"' : '' ?> href="<?= $escape($url($name)) ?>"><?= $escape($label) ?></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($notice !== null): ?>
        <div class="alert alert-success" role="status"><?= $escape($notice) ?></div>
      <?php endif; ?>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger" role="alert"><?= $escape($error) ?></div>
      <?php endif; ?>

      <?php if ($tab === 'about'): ?>
        <?php $available = $installed !== null && $remote !== null && version_compare($remote, $installed, '>'); ?>
        <dl class="row">
          <dt class="col-sm-4">Installed version</dt>
          <dd class="col-sm-8"><?= $escape($installed ?? 'Unknown') ?></dd>
          <dt class="col-sm-4">Repository version</dt>
          <dd class="col-sm-8"><?= $escape($remote ?? 'Unavailable') ?></dd>
          <dt class="col-sm-4">Source code</dt>
          <dd class="col-sm-8"><a href="<?= $escape($repository) ?>">Pitus660/RaspAP-Plugin-FanControl</a></dd>
        </dl>
        <?php if ($remote === null): ?>
          <p>Could not reach GitHub. Refresh to check again.</p>
        <?php elseif ($available): ?>
          <p>A newer version is available.</p>
        <?php elseif ($installed === $remote): ?>
          <p>You are up to date.</p>
        <?php endif; ?>
        <?php if (!$updaterReady): ?>
          <p>Run the host installer to enable web updates.</p>
        <?php endif; ?>
        <form action="<?= $escape($url('about')) ?>" method="post">
          <?= CSRF::hiddenField() ?>
          <button class="btn btn-primary" type="submit" name="operation" value="update"<?= $available && $canChange && $updaterReady ? '' : ' disabled' ?>>Update plugin</button>
        </form>

      <?php else: ?>
      <div id="fan-control-status" role="status" class="mb-4">
        <?php if (!$status || time() - (int) ($status['updated'] ?? 0) > 15): ?>
          <div class="alert alert-warning">Controller is unavailable. Check the fan service.</div>
        <?php else: ?>
          <div class="row g-2">
            <div class="col-sm-4"><div class="border rounded p-3"><small>CPU temperature</small><div class="h4 mb-0"><?= $escape($status['temperature'] ?? '—') ?> °C</div></div></div>
            <div class="col-sm-4"><div class="border rounded p-3"><small>PWM duty</small><div class="h4 mb-0"><?= $escape($status['duty'] ?? '—') ?>%</div></div></div>
            <div class="col-sm-4"><div class="border rounded p-3"><small>Controller</small><div class="h5 mb-0"><?= $escape($status['state'] ?? 'Unknown') ?></div></div></div>
          </div>
          <?php if (!empty($status['error'])): ?><div class="alert alert-warning mt-2"><?= $escape($status['error']) ?></div><?php endif; ?>
          <p class="text-muted small mt-2 mb-0">GPIO <?= $escape($status['gpio'] ?? '—') ?> · <?= $escape($status['clock'] ?? '') ?> · PWM duty is the requested signal. RPM requires a tachometer connection.</p>
        <?php endif; ?>
      </div>
      <?php if (!$config): ?><div class="alert alert-warning">Run the host installer to enable configuration.</div><?php endif; ?>
      <form method="post">
        <?= CSRF::hiddenField() ?>
        <fieldset<?= $canChange && $config ? '' : ' disabled' ?>>
          <div<?= $tab === 'control' ? '' : ' hidden' ?>>
          <h2 class="h6">Control</h2>
          <label for="fan-mode" class="form-label">Mode</label>
          <select class="form-select mb-3" id="fan-mode" name="mode">
            <option value="auto"<?= $settings['mode'] === 'auto' ? ' selected' : '' ?>>Automatic</option>
            <option value="manual"<?= $settings['mode'] === 'manual' ? ' selected' : '' ?>>Manual</option>
          </select>
          <label for="fan-manual" class="form-label">Manual PWM (%)</label>
          <input class="form-control mb-4" type="number" min="0" max="100" required id="fan-manual" name="manual_duty" value="<?= $escape($settings['manual_duty']) ?>">
          <p>Set Manual to 0% to stop the fan or 100% for full speed. Automatic uses the curve and night schedule in Settings.</p>
          </div>
          <div<?= $tab === 'settings' ? '' : ' hidden' ?>>
          <label for="fan-pin" class="form-label">PWM signal · BCM GPIO</label>
          <select class="form-select" name="gpio" id="fan-pin">
            <?php foreach (array_combine(range(2, 27), [3,5,7,29,31,26,24,21,19,23,32,33,8,10,36,11,12,35,38,40,15,16,18,22,37,13]) as $gpio => $physical): ?>
              <option value="<?= $gpio ?>"<?= $settings['gpio'] === $gpio ? ' selected' : '' ?>>GPIO<?= $gpio ?> · Pin <?= $physical ?><?= $gpio === 14 ? ' (default)' : '' ?></option>
            <?php endforeach; ?>
          </select>
          <p class="small text-muted">Choose the connected signal pin. Free it from other services first. GPIO14 shares the serial port. Times follow the router clock.</p>
          <h2 class="h6">Temperature curve</h2>
          <p class="text-muted small">Automatic mode interpolates between these points.</p>
          <div class="table-responsive">
            <table class="table table-sm">
              <thead><tr><th>Point</th><th>Temperature (°C)</th><th>PWM (%)</th></tr></thead>
              <tbody>
              <?php foreach ($settings['points'] as $i => $point): ?>
                <tr>
                  <th scope="row"><?= $escape($i + 1) ?></th>
                  <td><input aria-label="Point <?= $escape($i + 1) ?> temperature" class="form-control" type="number" min="25" max="85" required name="temp<?= $escape($i) ?>" value="<?= $escape($point['temp']) ?>"></td>
                  <td><input aria-label="Point <?= $escape($i + 1) ?> PWM" class="form-control" type="number" min="0" max="100" required name="duty<?= $escape($i) ?>" value="<?= $escape($point['duty']) ?>"></td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <h2 class="h6 mt-4">Night schedule</h2>
          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="night_enabled" value="1" id="fan-night"<?= $settings['night_enabled'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="fan-night">Stop the fan during the night in automatic mode</label>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-sm-6"><label class="form-label" for="fan-start">From</label><input class="form-control" id="fan-start" name="night_start" type="time" required value="<?= $escape($settings['night_start']) ?>"></div>
            <div class="col-sm-6"><label class="form-label" for="fan-end">Until</label><input class="form-control" id="fan-end" name="night_end" type="time" required value="<?= $escape($settings['night_end']) ?>"></div>
          </div>
          <label class="form-label" for="fan-safety">Safety temperature (°C)</label>
          <input class="form-control mb-2" id="fan-safety" name="safety_temp" type="number" min="45" max="80" required value="<?= $escape($settings['safety_temp']) ?>">
          <p class="text-muted small">At this temperature the fan runs at 100%, including during the night or in manual mode. The override clears 3 °C below the threshold.</p>
          </div>
          <button type="submit" class="btn btn-primary">Save settings</button>
        </fieldset>
      </form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>
<?php if ($canView): ?>
<script>
(() => {
  const status = document.getElementById('fan-control-status');
  if (!status || window.fanControlRefresh) return;
  window.fanControlRefresh = true;
  const refresh = async () => {
    if (!status.isConnected) { window.fanControlRefresh = false; return; }
    try {
      const response = await fetch(window.location.href, {cache: 'no-store', credentials: 'same-origin'});
      if (response.ok) {
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const next = page.getElementById('fan-control-status');
        if (!next) throw new Error();
        status.innerHTML = next.innerHTML;
      }
      else throw new Error();
    } catch (_) { status.textContent = 'Live status unavailable. Reconnecting…'; }
    if (status.isConnected) window.setTimeout(refresh, 5000);
    else window.fanControlRefresh = false;
  };
  window.setTimeout(refresh, 5000);
})();
</script>
<?php endif; ?>
