<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\TestCase;

final class UiSecurityConfigTest extends TestCase
{
    public function test_login_is_required_by_default(): void
    {
        $root = dirname(__DIR__, 3);
        $config = $this->configWithoutUiLoginEnvironment($root);
        $this->assertTrue($config['ui_login_required']);
    }

    /** @return array<string, mixed> */
    private function configWithoutUiLoginEnvironment(string $root): array
    {
        $name = 'JAVMETA_UI_LOGIN_REQUIRED';
        $previousProcessValue = getenv($name);
        $hadEnvValue = array_key_exists($name, $_ENV);
        $previousEnvValue = $_ENV[$name] ?? null;
        $hadServerValue = array_key_exists($name, $_SERVER);
        $previousServerValue = $_SERVER[$name] ?? null;

        try {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return require $root . '/config/javmeta.php';
        } finally {
            if ($previousProcessValue === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $previousProcessValue);
            }

            if ($hadEnvValue) {
                $_ENV[$name] = $previousEnvValue;
            } else {
                unset($_ENV[$name]);
            }

            if ($hadServerValue) {
                $_SERVER[$name] = $previousServerValue;
            } else {
                unset($_SERVER[$name]);
            }
        }
    }
}
