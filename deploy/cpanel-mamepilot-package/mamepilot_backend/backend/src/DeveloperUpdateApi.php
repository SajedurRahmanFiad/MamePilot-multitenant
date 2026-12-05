<?php

declare(strict_types=1);

namespace App;

final class DeveloperUpdateApi
{
    public function __construct(
        private Config $config,
        private Auth $auth,
        private string $projectRoot,
    ) {
    }

    public function fetchSettings(): array
    {
        $this->requireDeveloper();

        return [
            'enabled' => $this->boolConfig('UPDATE_ENABLED', false),
            'method' => $this->boolConfig('UPDATE_USE_GIT', false) ? 'git' : 'package',
            'currentVersion' => AppVersion::current($this->projectRoot),
        ];
    }

    public function setAutoUpdate(array $payload): array
    {
        $this->requireDeveloper();
        if (!is_bool($payload['enabled'] ?? null)) {
            throw new ApiException('Choose whether automatic updates should be enabled.', 400, 'INVALID_UPDATE_SETTING');
        }

        $enabled = $payload['enabled'];
        $this->writeEnabledSetting($enabled);

        return ['enabled' => $enabled];
    }

    public function runManualUpdate(): array
    {
        $this->requireDeveloper();
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }

        $config = Config::load($this->projectRoot);
        $manager = new UpdateManager($config, new Database($config));
        $result = $manager->update(true, true);

        return [
            'updated' => (bool) ($result['updated'] ?? false),
            'method' => (string) ($result['method'] ?? ''),
            'localVersion' => $result['localVersion'] ?? null,
            'remoteVersion' => $result['remoteVersion'] ?? null,
            'schema' => $result['database']['schema'] ?? null,
            'updatedAt' => $result['updatedAt'] ?? gmdate('c'),
        ];
    }

    private function requireDeveloper(): array
    {
        $user = $this->auth->requireUser();
        if (trim((string) ($user['role'] ?? '')) !== 'Developer') {
            throw new ApiException('Developer access required.', 403, 'DEVELOPER_ACCESS_REQUIRED');
        }

        return $user;
    }

    private function writeEnabledSetting(bool $enabled): void
    {
        $paths = [
            $this->projectRoot . DIRECTORY_SEPARATOR . '.env',
            $this->projectRoot . DIRECTORY_SEPARATOR . '.env.local',
            $this->projectRoot . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . '.env',
            $this->projectRoot . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . '.env.local',
        ];
        $target = null;
        $lastExisting = null;

        foreach ($paths as $path) {
            if (!is_file($path)) {
                continue;
            }
            $lastExisting = $path;
            $contents = file_get_contents($path);
            if ($contents !== false && preg_match('/^[ \t]*UPDATE_ENABLED[ \t]*=/m', $contents) === 1) {
                $target = $path;
            }
        }

        $target ??= $lastExisting ?? $paths[0];
        $contents = is_file($target) ? file_get_contents($target) : '';
        if ($contents === false) {
            throw new \RuntimeException('Could not read the environment settings file.');
        }

        $value = $enabled ? '1' : '0';
        if (preg_match('/^[ \t]*UPDATE_ENABLED[ \t]*=/m', $contents) === 1) {
            $updated = preg_replace('/^([ \t]*UPDATE_ENABLED[ \t]*=[ \t]*)[^\r\n]*/m', '$1' . $value, $contents);
        } else {
            $separator = $contents === '' || str_ends_with($contents, "\n") ? '' : PHP_EOL;
            $updated = $contents . $separator . 'UPDATE_ENABLED=' . $value . PHP_EOL;
        }

        if (!is_string($updated) || file_put_contents($target, $updated, LOCK_EX) === false) {
            throw new \RuntimeException('Could not update UPDATE_ENABLED in the environment settings file.');
        }
    }

    private function boolConfig(string $key, bool $default): bool
    {
        $value = trim((string) ($this->config->get($key, '') ?? ''));
        if ($value === '') {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }
}