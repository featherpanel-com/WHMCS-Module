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
 * Remembers which FeatherPanel account belongs to which WHMCS client, so later
 * services never depend on matching e-mail addresses again.
 */
interface UserStore
{
    /** @return array{panel_uuid:string, panel_username:string, created_by_module:bool}|null */
    public function find(int $clientId, string $panelUrl): ?array;

    public function save(int $clientId, string $panelUrl, string $uuid, string $username, bool $createdByModule): void;

    public function forget(int $clientId, string $panelUrl): void;
}

/** In-memory store (tests, or when the WHMCS database is not available). */
class MemoryUserStore implements UserStore
{
    /** @var array<string, array{panel_uuid:string, panel_username:string, created_by_module:bool}> */
    public $rows = [];

    public function find(int $clientId, string $panelUrl): ?array
    {
        return $this->rows[$clientId . '@' . $panelUrl] ?? null;
    }

    public function save(int $clientId, string $panelUrl, string $uuid, string $username, bool $createdByModule): void
    {
        $this->rows[$clientId . '@' . $panelUrl] = ['panel_uuid' => $uuid, 'panel_username' => $username, 'created_by_module' => $createdByModule];
    }

    public function forget(int $clientId, string $panelUrl): void
    {
        unset($this->rows[$clientId . '@' . $panelUrl]);
    }
}

/** Store backed by the WHMCS database (table mod_featherpanel_users, created on first use). */
class CapsuleUserStore implements UserStore
{
    public const TABLE = 'mod_featherpanel_users';
    /** @var bool */
    private static $ready = false;

    private function db(): string
    {
        $capsule = '\\WHMCS\\Database\\Capsule';
        if (!self::$ready) {
            $schema = $capsule::schema();
            if (!$schema->hasTable(self::TABLE)) {
                $schema->create(self::TABLE, function ($table) {
                    $table->increments('id');
                    $table->unsignedInteger('client_id');
                    $table->string('panel_url', 191);
                    $table->char('panel_uuid', 36);
                    $table->string('panel_username', 64);
                    $table->boolean('created_by_module')->default(false);
                    $table->timestamps();
                    $table->unique(['client_id', 'panel_url']);
                });
            }
            self::$ready = true;
        }

        return $capsule;
    }

    public function find(int $clientId, string $panelUrl): ?array
    {
        $capsule = $this->db();
        $row = $capsule::table(self::TABLE)->where('client_id', $clientId)->where('panel_url', $panelUrl)->first();
        if (!$row) {
            return null;
        }

        return ['panel_uuid' => (string) $row->panel_uuid, 'panel_username' => (string) $row->panel_username, 'created_by_module' => (bool) $row->created_by_module];
    }

    public function save(int $clientId, string $panelUrl, string $uuid, string $username, bool $createdByModule): void
    {
        $capsule = $this->db();
        $now = date('Y-m-d H:i:s');
        $existing = $capsule::table(self::TABLE)->where('client_id', $clientId)->where('panel_url', $panelUrl)->first();
        if ($existing) {
            $capsule::table(self::TABLE)->where('id', $existing->id)->update(['panel_uuid' => $uuid, 'panel_username' => $username, 'updated_at' => $now]);

            return;
        }
        $capsule::table(self::TABLE)->insert(['client_id' => $clientId, 'panel_url' => $panelUrl, 'panel_uuid' => $uuid, 'panel_username' => $username, 'created_by_module' => $createdByModule ? 1 : 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    public function forget(int $clientId, string $panelUrl): void
    {
        $capsule = $this->db();
        $capsule::table(self::TABLE)->where('client_id', $clientId)->where('panel_url', $panelUrl)->delete();
    }
}
