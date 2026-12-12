<?php

it('defaults Scout to the database driver when SCOUT_DRIVER is unset', function (): void {
    $previous = getenv('SCOUT_DRIVER');
    $hadEnv = array_key_exists('SCOUT_DRIVER', $_ENV);
    $previousEnv = $_ENV['SCOUT_DRIVER'] ?? null;
    $hadServer = array_key_exists('SCOUT_DRIVER', $_SERVER);
    $previousServer = $_SERVER['SCOUT_DRIVER'] ?? null;

    putenv('SCOUT_DRIVER');
    unset($_ENV['SCOUT_DRIVER'], $_SERVER['SCOUT_DRIVER']);

    try {
        $config = require base_path('config/scout.php');

        expect($config['driver'])->toBe('database');
    } finally {
        if ($previous !== false) {
            putenv('SCOUT_DRIVER='.$previous);
        }
        if ($hadEnv) {
            $_ENV['SCOUT_DRIVER'] = $previousEnv;
        }
        if ($hadServer) {
            $_SERVER['SCOUT_DRIVER'] = $previousServer;
        }
    }
});

it('sets SCOUT_DRIVER=database in .env.example', function (): void {
    $envExample = file_get_contents(base_path('.env.example'));

    expect($envExample)->toContain("\nSCOUT_DRIVER=database\n");
});
