<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/tools/install_manager_qwen_shadow_pilot.php';

(static function (): void {
    $checks = 0;
    $check = static function (bool $ok, string $label) use (&$checks): void {
        if (!$ok) throw new RuntimeException('Qwen pilot installer: ' . $label);
        $checks++;
    };
    $scratch = realpath(sys_get_temp_dir());
    if ($scratch === false) throw new RuntimeException('Qwen pilot fixture scratch unavailable');
    $temporary = $scratch . '/qwen-pilot-install-fixture-' . bin2hex(random_bytes(6));
    if (!mkdir($temporary, 0700)) throw new RuntimeException('Qwen pilot fixture unavailable');
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') $remove($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (is_file($path) || is_link($path)) {
            unlink($path);
        }
    };
    $fixture = static function (string $name) use ($temporary): array {
        $app = $temporary . '/' . $name . '/data/www/app.anytoour.test';
        $directory = dirname($app, 2) . '/private/manager-qwen-shadow';
        if (!mkdir($app, 0700, true) || !mkdir($directory, 0700, true)) {
            throw new RuntimeException('Qwen pilot fixture directories unavailable');
        }
        return [$app, $directory, $directory . '/config.json', $directory . '/ledger'];
    };

    $expected = str_repeat('a', 40);
    $head = static fn(string $root): string => $expected;
    $mustNotProbe = static function (): never {
        throw new RuntimeException('unexpected Qwen pilot model probe');
    };

    try {
        [$app, , $config, $ledger] = $fixture('stale-source');
        $status = ManagerQwenShadowPilotInstaller::install($app, str_repeat('b', 40), $head, $mustNotProbe);
        $check($status === 'source_changed' && !file_exists($config) && !file_exists($ledger),
            'stale source makes no writes and never probes');

        [$app, $directory, $config, $ledger] = $fixture('unsafe-directory');
        chmod($directory, 0750);
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $mustNotProbe);
        $check($status === 'unavailable' && !file_exists($config) && !file_exists($ledger),
            'a directory accessible to other users fails closed');

        [$app, , $config, $ledger] = $fixture('unready-model');
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, static fn(): bool => false);
        $check($status === 'not_ready' && !file_exists($config) && !file_exists($ledger),
            'model unavailable publishes neither config nor new ledger');

        [$app, , $config, $ledger] = $fixture('moved-source');
        $checksOfHead = 0;
        $moving = static function (string $root) use (&$checksOfHead, $expected): string {
            return ++$checksOfHead === 1 ? $expected : str_repeat('b', 40);
        };
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $moving, static fn(): bool => true);
        $check($status === 'source_changed' && !file_exists($config) && !file_exists($ledger),
            'source change during readiness proof prevents publication');

        [$app, $directory, $config, $ledger] = $fixture('initial-enable');
        $probe = static fn(string $root, string $private): bool => $root === $app && $private === $directory;
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $probe);
        $check($status === 'enabled' && ManagerQwenShadowLedger::privateFile($config)
            && ManagerQwenShadowLedger::privateDirectory($ledger), 'new config and ledger are owner-only');
        $settings = ManagerQwenShadowLedger::read($config, 8192);
        $check($settings === ['enabled'=>true, 'model_id'=>'qwen4-anytour', 'transport'=>'epyc_ssh',
            'ledger_dir'=>$ledger, 'manager_ids'=>'all'], 'exact enabled scope and transport');
        $before = file_get_contents($config);
        $repeat = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $mustNotProbe);
        $check($repeat === 'preserved' && file_get_contents($config) === $before,
            'an existing enabled config is preserved byte for byte');
        file_put_contents($config, "{\"enabled\":false}\n");
        $disabled = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $mustNotProbe);
        $check($disabled === 'preserved' && file_get_contents($config) === "{\"enabled\":false}\n",
            'an explicit disable is preserved across installer invocation');

        [$app, , $config, $ledger] = $fixture('different-active-config');
        $before = "{\"enabled\":true,\"manager_ids\":[23]}\n";
        file_put_contents($config, $before);
        chmod($config, 0600);
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $mustNotProbe);
        $check($status === 'preserved' && file_get_contents($config) === $before && !file_exists($ledger),
            'an existing active configuration is not taken over');

        [$app, , $config, $ledger] = $fixture('foreign-config');
        $external = dirname($config) . '/operator-config.json';
        file_put_contents($external, 'keep');
        symlink($external, $config);
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $mustNotProbe);
        $check($status === 'preserved' && is_link($config) && file_get_contents($external) === 'keep'
            && !file_exists($ledger), 'a symlink config is preserved without following it');

        [$app, , $config, $ledger] = $fixture('existing-ledger');
        mkdir($ledger, 0700);
        $receipt = $ledger . '/old-receipt.json';
        file_put_contents($receipt, 'pre-existing private ledger');
        chmod($receipt, 0600);
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, static fn(): bool => true);
        $check($status === 'enabled' && is_file($config) && file_get_contents($receipt) === 'pre-existing private ledger',
            'an existing coherent ledger is preserved');

        [$app, , $config, $ledger] = $fixture('unsafe-ledger');
        mkdir($ledger, 0750);
        chmod($ledger, 0750);
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $head, $mustNotProbe);
        $check($status === 'preserved' && !file_exists($config) && (fileperms($ledger) & 0777) === 0750,
            'an unexpected ledger mode is not changed');

        [$app, $directory, $config] = $fixture('concurrent-config');
        $checksOfHead = 0;
        $racing = static function (string $root) use (&$checksOfHead, $expected, $config): string {
            if (++$checksOfHead === 3) file_put_contents($config, 'concurrent operator config');
            return $expected;
        };
        $status = ManagerQwenShadowPilotInstaller::install($app, $expected, $racing, static fn(): bool => true);
        $check($status === 'preserved' && file_get_contents($config) === 'concurrent operator config'
            && glob($directory . '/.pilot-config-*.tmp') === [], 'concurrent config survives real no-clobber publication');

        echo 'Manager Qwen pilot installer: ' . $checks . " checks passed\n";
    } finally {
        $remove($temporary);
    }
})();
