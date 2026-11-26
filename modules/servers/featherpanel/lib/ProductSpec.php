<?php

/*
 * FeatherPanel provisioning module for WHMCS.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * Licensed under the MIT License. See LICENSE in the module root.
 */

namespace FeatherPanel\Whmcs;

/**
 * Product settings for one service: product config options (configoption1..24),
 * overridden by Configurable Options and then Custom Fields with a matching name.
 */
class ProductSpec
{
    public const TYPE_GAME = 'game';
    public const TYPE_VDS = 'vds';
    public const TYPE_WEB = 'webspace';

    /**
     * configoptionN index => setting key. The order is the order of ConfigOptions().
     */
    public const FIELDS = [
        1 => 'type',
        2 => 'node_id',
        3 => 'template_id',
        4 => 'hosting_package_id',
        5 => 'memory',
        6 => 'disk',
        7 => 'cpu',
        8 => 'swap',
        9 => 'io',
        10 => 'sockets',
        11 => 'databases',
        12 => 'backups',
        13 => 'allocations',
        14 => 'mailboxes',
        15 => 'bandwidth',
        16 => 'image',
        17 => 'startup',
        18 => 'environment',
        19 => 'ci_user',
        20 => 'storage',
        21 => 'bridge',
        22 => 'ssl',
        23 => 'name',
        24 => 'advanced',
    ];

    /** Aliases accepted for configurable option / custom field names. */
    private const ALIASES = [
        'product_type' => 'type',
        'node' => 'node_id',
        'nodes' => 'node_id',
        'spell' => 'template_id',
        'spell_id' => 'template_id',
        'egg' => 'template_id',
        'egg_id' => 'template_id',
        'template' => 'template_id',
        'os' => 'template_id',
        'webplate' => 'template_id',
        'webplate_id' => 'template_id',
        'hosting_package' => 'hosting_package_id',
        'package' => 'hosting_package_id',
        'ram' => 'memory',
        'cores' => 'cpu',
        'cpu_cores' => 'cpu',
        'database_limit' => 'databases',
        'backup_limit' => 'backups',
        'allocation_limit' => 'allocations',
        'ports' => 'allocations',
        'mailbox_limit' => 'mailboxes',
        'bandwidth_gb' => 'bandwidth',
        'bandwidth_limit_gb' => 'bandwidth',
        'docker_image' => 'image',
        'server_name' => 'name',
    ];

    /** @var array<string, string> */
    private $values = [];
    /** @var array<string, string> */
    private $advanced = [];
    /** @var array<string, string> */
    private $environment = [];

    /**
     * @param array<string, mixed> $params WHMCS module params
     */
    public static function fromParams(array $params): self
    {
        $spec = new self();
        foreach (self::FIELDS as $index => $key) {
            $value = $params['configoption' . $index] ?? '';
            $spec->values[$key] = is_scalar($value) ? trim((string) $value) : '';
        }
        $spec->advanced = self::parseKeyValues($spec->values['advanced'] ?? '');
        $spec->environment = self::parseKeyValues($spec->values['environment'] ?? '');

        // Configurable Options first, Custom Fields win (they are per service).
        foreach (['configoptions', 'customfields'] as $source) {
            $overrides = $params[$source] ?? [];
            if (!is_array($overrides)) {
                continue;
            }
            foreach ($overrides as $name => $value) {
                $spec->applyOverride((string) $name, $value);
            }
        }

        return $spec;
    }

    /**
     * @param mixed $value
     */
    private function applyOverride(string $name, $value): void
    {
        if (!is_scalar($value)) {
            return;
        }
        $value = trim((string) $value);
        $rawName = trim(explode('|', $name, 2)[0]);
        if ($rawName === '' || $value === '') {
            return;
        }

        // Upper-case names are game environment variables (e.g. MINECRAFT_VERSION).
        if (preg_match('/^[A-Z][A-Z0-9_]*$/', $rawName)) {
            $this->environment[$rawName] = $value;

            return;
        }

        $key = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $rawName) ?? '');
        $key = trim($key, '_');
        if (substr($key, -3) === '_gb' && in_array(substr($key, 0, -3), ['memory', 'ram', 'disk', 'swap'], true)) {
            $base = self::ALIASES[substr($key, 0, -3)] ?? substr($key, 0, -3);
            $this->values[$base] = (string) ((float) $value * 1024);

            return;
        }
        if (substr($key, 0, 4) === 'env_') {
            $this->environment[strtoupper(substr($key, 4))] = $value;

            return;
        }
        $key = self::ALIASES[$key] ?? $key;
        if (in_array($key, self::FIELDS, true) && $key !== 'advanced' && $key !== 'environment') {
            $this->values[$key] = $value;

            return;
        }
        if (in_array($key, self::ADVANCED_KEYS, true)) {
            $this->advanced[$key] = $value;
        }
    }

    /** Advanced option keys that may also be set per service. */
    public const ADVANCED_KEYS = ['start_on_completion', 'skip_scripts', 'threads', 'external_id_prefix', 'oom_disabled', 'on_boot', 'vds_wait_seconds', 'disk_key', 'allowed_roles', 'trust_email', 'document_root', 'suspend_reason'];

    /**
     * Parse "key=value" lines (also "key: value"; # comments and blank lines ignored).
     *
     * @return array<string, string>
     */
    public static function parseKeyValues(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n|;/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/\s*[=:]\s*/', $line, 2);
            if (!$parts || count($parts) < 2 || trim($parts[0]) === '') {
                continue;
            }
            $out[trim($parts[0])] = trim($parts[1]);
        }

        return $out;
    }

    public function type(): string
    {
        $type = strtolower($this->values['type'] ?? '');
        switch ($type) {
            case 'vds':
            case 'vps':
            case 'vm':
                return self::TYPE_VDS;
            case 'webspace':
            case 'web':
            case 'webhosting':
            case 'hosting':
                return self::TYPE_WEB;
            default:
                return self::TYPE_GAME;
        }
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->values[$key] ?? '';

        return $value === '' ? $default : $value;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->values[$key] ?? '';
        if ($value === '' || !is_numeric($value)) {
            return $default;
        }

        return (int) round((float) $value);
    }

    public function float(string $key, float $default = 0.0): float
    {
        $value = $this->values[$key] ?? '';

        return $value === '' || !is_numeric($value) ? $default : (float) $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        return self::toBool($this->values[$key] ?? '', $default);
    }

    /**
     * @return list<int>
     */
    public function ids(string $key): array
    {
        $ids = [];
        foreach (preg_split('/[\s,]+/', $this->values[$key] ?? '') ?: [] as $part) {
            if (ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }

        return array_values(array_unique($ids));
    }

    public function advanced(string $key, string $default = ''): string
    {
        $value = $this->advanced[$key] ?? '';

        return $value === '' ? $default : $value;
    }

    public function advancedBool(string $key, bool $default = false): bool
    {
        return self::toBool($this->advanced[$key] ?? '', $default);
    }

    /** @return array<string, string> */
    public function environment(): array
    {
        return $this->environment;
    }

    private static function toBool(string $value, bool $default): bool
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return $default;
        }

        return in_array($value, ['1', 'on', 'yes', 'true', 'y'], true);
    }
}
