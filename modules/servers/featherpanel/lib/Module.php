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
 * Lifecycle logic for one WHMCS service. featherpanel.php only maps WHMCS calls onto this.
 *
 * Every panel object carries external_id "<prefix>-<serviceid>" (default prefix "whmcs"),
 * so each action first looks the object up by that id. That makes CreateAccount safe to
 * re-run and lets Suspend/Terminate find the object without any extra WHMCS storage.
 */
class Module
{
    public const VERSION = '1.0.0';

    /** @var ApiClient */
    private $api;
    /** @var array<string, mixed> */
    private $params;
    /** @var ProductSpec */
    private $spec;
    /** @var UserStore */
    private $users;
    /** @var callable */
    private $sleep;

    /** @var list<string> */
    public $notes = [];

    /**
     * @param array<string, mixed> $params WHMCS module params
     */
    public function __construct(ApiClient $api, array $params, UserStore $users, ?callable $sleep = null)
    {
        $this->api = $api;
        $this->params = $params;
        $this->spec = ProductSpec::fromParams($params);
        $this->users = $users;
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function spec(): ProductSpec
    {
        return $this->spec;
    }

    public function externalId(): string
    {
        $prefix = $this->spec->advanced('external_id_prefix', 'whmcs');
        $prefix = preg_replace('/[^A-Za-z0-9._:@-]/', '', $prefix) ?: 'whmcs';

        return $prefix . '-' . (int) ($this->params['serviceid'] ?? 0);
    }

    // ---------------------------------------------------------------------
    // Lookup
    // ---------------------------------------------------------------------

    /**
     * Find this service's panel object.
     *
     * @return array{type:string, id:string, data:array<string, mixed>, pending?:string}|null
     */
    public function find(): ?array
    {
        $ext = rawurlencode($this->externalId());
        $type = $this->spec->type();
        try {
            if ($type === ProductSpec::TYPE_VDS) {
                $data = $this->api->get('/api/admin/vm-instances/external/' . $ext);
                $instance = $data['instance'] ?? $data;

                return ['type' => $type, 'id' => (string) $instance['id'], 'data' => $instance];
            }
            if ($type === ProductSpec::TYPE_WEB) {
                $data = $this->api->get('/api/admin/webspaces/external/' . $ext);

                return ['type' => $type, 'id' => (string) $data['uuid'], 'data' => $data];
            }
            $data = $this->api->get('/api/admin/servers/external/' . $ext);

            return ['type' => $type, 'id' => (string) $data['id'], 'data' => $data];
        } catch (ApiException $e) {
            if ($e->errorCode === 'API_ROUTE_NOT_FOUND') {
                throw new ApiException('This FeatherPanel has no external-id lookup for ' . $type . ' services. Update FeatherPanel to v1.5.6 or newer.', 404, 'API_ROUTE_NOT_FOUND');
            }
            if ($e->status === 404) {
                if ($type === ProductSpec::TYPE_VDS && !empty($e->data['creation_id'])) {
                    return ['type' => $type, 'id' => '', 'data' => $e->data, 'pending' => (string) $e->data['creation_id']];
                }

                return null;
            }
            throw $e;
        }
    }

    /**
     * @return array{type:string, id:string, data:array<string, mixed>}
     */
    private function require(): array
    {
        $found = $this->find();
        if ($found === null) {
            throw new ApiException('No FeatherPanel object with external id ' . $this->externalId() . ' was found.', 404);
        }
        if (isset($found['pending'])) {
            throw new ApiException('The VDS for ' . $this->externalId() . ' is still being created (task ' . $found['pending'] . '). Try again in a minute.', 409);
        }

        return $found;
    }

    // ---------------------------------------------------------------------
    // Users
    // ---------------------------------------------------------------------

    /**
     * Return the panel user for this WHMCS client, creating it when needed.
     *
     * @return array{id:int, uuid:string, username:string, created:bool}
     */
    public function ensureUser(): array
    {
        $clientId = (int) ($this->params['userid'] ?? 0);
        $panel = $this->api->baseUrl();
        $mapped = $clientId > 0 ? $this->users->find($clientId, $panel) : null;
        if ($mapped !== null) {
            try {
                $data = $this->api->get('/api/admin/users/' . rawurlencode($mapped['panel_uuid']));
                $user = $data['user'] ?? $data;

                return ['id' => (int) $user['id'], 'uuid' => (string) $user['uuid'], 'username' => (string) $user['username'], 'created' => false];
            } catch (ApiException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
                $this->users->forget($clientId, $panel); // panel user was removed; fall through
            }
        }

        $client = is_array($this->params['clientsdetails'] ?? null) ? $this->params['clientsdetails'] : [];
        $email = strtolower(trim((string) ($client['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiException('The WHMCS client has no valid e-mail address.');
        }

        $existing = $this->findUserByEmail($email);
        if ($existing !== null) {
            $this->assertLinkable($existing, $client);
            $this->users->save($clientId, $panel, (string) $existing['uuid'], (string) $existing['username'], false);
            $this->notes[] = 'Linked existing FeatherPanel user ' . $existing['username'];

            return ['id' => (int) $existing['id'], 'uuid' => (string) $existing['uuid'], 'username' => (string) $existing['username'], 'created' => false];
        }

        $password = (string) ($this->params['password'] ?? '');
        if (strlen($password) < 8) {
            $password = self::randomPassword();
        }
        $base = $this->usernameBase($client, $email);
        $lastError = null;
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $username = $attempt === 0 ? $base : substr($base, 0, 26) . '_' . substr(bin2hex(random_bytes(3)), 0, 5);
            try {
                $created = $this->api->put('/api/admin/users', [
                    'username' => $username,
                    'first_name' => self::namePart((string) ($client['firstname'] ?? ''), 'Client'),
                    'last_name' => self::namePart((string) ($client['lastname'] ?? ''), (string) $clientId),
                    'email' => $email,
                    'password' => $password,
                ]);
                $uuid = (string) ($created['uuid'] ?? '');
                $this->users->save($clientId, $panel, $uuid, $username, true);

                return ['id' => (int) ($created['user_id'] ?? 0), 'uuid' => $uuid, 'username' => $username, 'created' => true];
            } catch (ApiException $e) {
                $lastError = $e;
                if ($e->status !== 409) {
                    throw $e;
                }
                // 409: e-mail taken (race) or username taken; re-check e-mail before retrying.
                $existing = $this->findUserByEmail($email);
                if ($existing !== null) {
                    $this->assertLinkable($existing, $client);
                    $this->users->save($clientId, $panel, (string) $existing['uuid'], (string) $existing['username'], false);

                    return ['id' => (int) $existing['id'], 'uuid' => (string) $existing['uuid'], 'username' => (string) $existing['username'], 'created' => false];
                }
            }
        }

        throw $lastError ?? new ApiException('Could not create the FeatherPanel user.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findUserByEmail(string $email): ?array
    {
        $data = $this->api->get('/api/admin/users', ['search' => $email, 'limit' => 50]);
        foreach ($data['users'] ?? [] as $user) {
            if (is_array($user) && strtolower((string) ($user['email'] ?? '')) === $email) {
                return $user;
            }
        }

        return null;
    }

    /**
     * Linking an existing panel account by e-mail gives the WHMCS client control of it
     * (SSO, password reset). Only allow that for plain user roles, and only when WHMCS
     * has verified the e-mail (or the admin trusts WHMCS e-mails).
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $client
     */
    private function assertLinkable(array $user, array $client): void
    {
        if (!$this->roleAllowed($user)) {
            throw new ApiException('A FeatherPanel account with this e-mail exists but has a staff role; it will not be linked to a WHMCS client automatically.');
        }
        $verified = !empty($client['email_verified']) || !empty($client['emailverified']);
        if (!$verified && !$this->spec->advancedBool('trust_email', false)) {
            throw new ApiException('A FeatherPanel account with this e-mail already exists. Verify the client e-mail in WHMCS or set trust_email=1 in the product Advanced options to link it.');
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function roleAllowed(array $user): bool
    {
        $allowed = array_filter(array_map('trim', explode(',', strtolower($this->spec->advanced('allowed_roles', 'user')))));
        $role = $user['role'] ?? null;
        $name = strtolower((string) (is_array($role) ? ($role['name'] ?? '') : $role));

        return $name !== '' && in_array($name, $allowed, true);
    }

    /**
     * @param array<string, mixed> $client
     */
    private function usernameBase(array $client, string $email): string
    {
        $candidates = [(string) ($this->params['username'] ?? ''), strstr($email, '@', true) ?: ''];
        foreach ($candidates as $candidate) {
            $clean = preg_replace('/[^A-Za-z0-9_]/', '_', $candidate) ?? '';
            $clean = trim(preg_replace('/_+/', '_', $clean) ?? '', '_');
            if (strlen($clean) >= 3) {
                return substr($clean, 0, 32);
            }
        }

        return 'client_' . (int) ($client['userid'] ?? $this->params['userid'] ?? 0);
    }

    private static function namePart(string $value, string $fallback): string
    {
        $value = trim($value);

        return substr($value !== '' ? $value : $fallback, 0, 64);
    }

    public static function randomPassword(int $length = 20): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; ++$i) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    // ---------------------------------------------------------------------
    // Create
    // ---------------------------------------------------------------------

    /**
     * @return array{status:string, type:string, id:string, username:string, ip?:string}
     */
    public function create(): array
    {
        $found = $this->find();
        $user = $this->ensureUser();
        if ($found !== null) {
            return $this->finishExisting($found, $user);
        }

        try {
            switch ($this->spec->type()) {
                case ProductSpec::TYPE_VDS:
                    return $this->createVds($user);
                case ProductSpec::TYPE_WEB:
                    return $this->createWebSpace($user);
                default:
                    return $this->createGame($user);
            }
        } catch (ApiException $e) {
            if ($e->errorCode === 'EXTERNAL_ID_LOCKED') {
                // Another request (e.g. a parallel cron run) is provisioning this service right now.
                throw new ApiException('This service is being provisioned by another request right now. Try again in a minute.', 409, 'EXTERNAL_ID_LOCKED');
            }
            throw $e;
        }
    }

    /**
     * CreateAccount re-run for an object that already exists: report it, finish a
     * half-done WebSpace, and refuse when it belongs to a different panel user.
     *
     * @param array{type:string, id:string, data:array<string, mixed>, pending?:string} $found
     * @param array{id:int, uuid:string, username:string, created:bool} $user
     *
     * @return array{status:string, type:string, id:string, username:string, ip?:string}
     */
    private function finishExisting(array $found, array $user): array
    {
        if (isset($found['pending'])) {
            return $this->waitForVds($found['pending'], $user);
        }
        $data = $found['data'];
        $owner = $found['type'] === ProductSpec::TYPE_VDS ? (string) ($data['user_uuid'] ?? '') : (string) ($data['owner_id'] ?? '');
        $expected = $found['type'] === ProductSpec::TYPE_VDS ? $user['uuid'] : (string) $user['id'];
        if ($owner !== '' && $owner !== $expected) {
            throw new ApiException('External id ' . $this->externalId() . ' already exists in FeatherPanel and belongs to another user.', 409);
        }
        if ($found['type'] === ProductSpec::TYPE_WEB && ($data['status'] ?? '') === 'daemon_sync_failed') {
            $this->api->post('/api/admin/webspaces/' . rawurlencode($found['id']) . '/sync');
            $this->notes[] = 'Re-sent the WebSpace to its web node.';
        }

        return ['status' => 'exists', 'type' => $found['type'], 'id' => $found['id'], 'username' => $user['username']] + $this->ipOf($found);
    }

    /**
     * @param array{id:int, uuid:string, username:string, created:bool} $user
     *
     * @return array{status:string, type:string, id:string, username:string, ip?:string}
     */
    private function createGame(array $user): array
    {
        $s = $this->spec;
        $spellId = $s->int('template_id');
        if ($spellId <= 0) {
            throw new ApiException('Set the Spell ID (Template ID) on the product.');
        }
        $nodes = $s->ids('node_id');
        if ($nodes === []) {
            throw new ApiException('Set at least one Node ID on the product.');
        }

        $spellData = $this->api->get('/api/admin/spells/' . $spellId);
        $spell = $spellData['spell'] ?? $spellData;
        $varsData = $this->api->get('/api/admin/spells/' . $spellId . '/variables');
        $variables = $this->buildVariables($varsData['variables'] ?? []);

        $image = $s->string('image');
        if ($image === '') {
            $images = json_decode((string) ($spell['docker_images'] ?? ''), true);
            if (is_array($images) && $images !== []) {
                $image = (string) reset($images);
            }
        }
        if ($image === '') {
            throw new ApiException('The spell has no Docker image; set Docker Image on the product.');
        }

        $payload = [
            'name' => $this->serverName(),
            'description' => 'WHMCS service #' . (int) ($this->params['serviceid'] ?? 0),
            'owner_id' => $user['id'],
            'memory' => $s->int('memory', 1024),
            'swap' => $s->int('swap', 0),
            'disk' => $s->int('disk', 5120),
            'io' => $s->int('io', 500),
            'cpu' => $s->int('cpu', 100),
            'realms_id' => (int) ($spell['realm_id'] ?? 0),
            'spell_id' => $spellId,
            'startup' => $s->string('startup', (string) ($spell['startup'] ?? '')),
            'image' => $image,
            'variables' => $variables,
            'database_limit' => $s->int('databases', 0),
            'backup_limit' => $s->int('backups', 0),
            'allocation_limit' => max(1, $s->int('allocations', 1)),
            'external_id' => $this->externalId(),
            'skip_scripts' => $s->advancedBool('skip_scripts', false),
        ];
        if ($s->advanced('threads') !== '') {
            $payload['threads'] = $s->advanced('threads');
        }
        if ($s->advanced('oom_disabled') !== '') {
            $payload['oom_disabled'] = $s->advancedBool('oom_disabled') ? 1 : 0;
        }

        $lastError = null;
        foreach ($nodes as $nodeId) {
            for ($attempt = 0; $attempt < 3; ++$attempt) {
                $alloc = $this->api->get('/api/admin/allocations', ['node_id' => $nodeId, 'not_used' => 'true', 'limit' => 1, 'page' => 1]);
                $allocation = $alloc['allocations'][0] ?? null;
                if (!is_array($allocation)) {
                    $lastError = new ApiException('Node ' . $nodeId . ' has no free allocation.');
                    break;
                }
                try {
                    $created = $this->api->put('/api/admin/servers', $payload + ['node_id' => $nodeId, 'allocation_id' => (int) $allocation['id']]);
                    $ip = (string) ($allocation['ip_alias'] ?? '') !== '' ? (string) $allocation['ip_alias'] : (string) ($allocation['ip'] ?? '');

                    return ['status' => 'created', 'type' => ProductSpec::TYPE_GAME, 'id' => (string) ($created['server_id'] ?? ''), 'username' => $user['username'], 'ip' => $ip . ':' . ($allocation['port'] ?? '')];
                } catch (ApiException $e) {
                    $lastError = $e;
                    if ($e->errorCode === 'EXTERNAL_ID_IN_USE') {
                        // A parallel run won the race: treat the existing server as ours.
                        $found = $this->find();
                        if ($found !== null) {
                            return $this->finishExisting($found, $user);
                        }
                    }
                    $message = strtolower($e->getMessage());
                    $allocationProblem = strpos($message, 'allocation') !== false;
                    if ($allocationProblem && $e->status >= 400 && $e->status < 500) {
                        continue; // allocation was taken meanwhile; pick the next one
                    }
                    if ($e->status >= 400 && $e->status < 500 && strpos($message, 'node') === false) {
                        throw $e; // payload problem; other nodes will fail the same way
                    }
                    break; // node-level problem: try the next node
                }
            }
        }

        throw $lastError ?? new ApiException('No node could take this server.');
    }

    /**
     * Spell variables keyed by env_variable: product/custom-field values first, then defaults.
     *
     * @param array<int, mixed> $definitions
     *
     * @return array<string, string>
     */
    private function buildVariables(array $definitions): array
    {
        $env = $this->spec->environment();
        $out = [];
        foreach ($definitions as $def) {
            if (!is_array($def) || empty($def['env_variable'])) {
                continue;
            }
            $key = (string) $def['env_variable'];
            $out[$key] = array_key_exists($key, $env) ? $env[$key] : (string) ($def['default_value'] ?? '');
        }

        return $out;
    }

    private function serverName(): string
    {
        $client = is_array($this->params['clientsdetails'] ?? null) ? $this->params['clientsdetails'] : [];
        $template = $this->spec->string('name', '{product} #{serviceid}');
        $name = strtr($template, [
            '{serviceid}' => (string) (int) ($this->params['serviceid'] ?? 0),
            '{domain}' => (string) ($this->params['domain'] ?? ''),
            '{username}' => (string) ($this->params['username'] ?? ''),
            '{product}' => (string) ($this->params['productname'] ?? $this->params['configoption0'] ?? 'Server'),
            '{client}' => trim(((string) ($client['firstname'] ?? '')) . ' ' . ((string) ($client['lastname'] ?? ''))),
            '{clientid}' => (string) (int) ($this->params['userid'] ?? 0),
        ]);
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        return substr($name !== '' ? $name : 'Service ' . (int) ($this->params['serviceid'] ?? 0), 0, 191);
    }

    /**
     * @param array{id:int, uuid:string, username:string, created:bool} $user
     *
     * @return array{status:string, type:string, id:string, username:string, ip?:string}
     */
    private function createVds(array $user): array
    {
        $s = $this->spec;
        $templateId = $s->int('template_id');
        $nodes = $s->ids('node_id');
        if ($templateId <= 0 || $nodes === []) {
            throw new ApiException('Set the VM Node ID and the VM Template ID on the product.');
        }
        $password = (string) ($this->params['password'] ?? '');
        if (strlen($password) < 8) {
            $password = self::randomPassword();
        }
        $payload = [
            'template_id' => $templateId,
            'user_uuid' => $user['uuid'],
            'hostname' => $this->vdsHostname(),
            'memory' => $s->int('memory', 1024),
            'cores' => max(1, $s->int('cpu', 1)),
            'cpus' => max(1, $s->int('sockets', 1)),
            'disk' => max(1, $s->int('disk', 20)),
            'backup_limit' => $s->int('backups', 0),
            'ci_user' => $s->string('ci_user', 'root'),
            'ci_password' => $password,
            'external_id' => $this->externalId(),
            'notes' => 'WHMCS service #' . (int) ($this->params['serviceid'] ?? 0),
        ];
        if ($s->string('storage') !== '') {
            $payload['storage'] = $s->string('storage');
        }
        if ($s->string('bridge') !== '') {
            $payload['bridge'] = $s->string('bridge');
        }
        if ($s->int('bandwidth') > 0) {
            $payload['bandwidth_limit_gb'] = $s->int('bandwidth');
        }
        if ($s->advanced('on_boot') !== '') {
            $payload['on_boot'] = $s->advancedBool('on_boot');
        }

        $lastError = null;
        foreach ($nodes as $nodeId) {
            try {
                $queued = $this->api->put('/api/admin/vm-instances', $payload + ['vm_node_id' => $nodeId]);

                return $this->waitForVds((string) ($queued['creation_id'] ?? ''), $user);
            } catch (ApiException $e) {
                $lastError = $e;
                if ($e->errorCode === 'CREATION_IN_PROGRESS' && !empty($e->data['creation_id'])) {
                    return $this->waitForVds((string) $e->data['creation_id'], $user);
                }
                if ($e->errorCode === 'EXTERNAL_ID_IN_USE') {
                    $found = $this->find();
                    if ($found !== null) {
                        return $this->finishExisting($found, $user);
                    }
                }
                // No free IP / node offline: try the next node. Validation errors stop here.
                $message = strtolower($e->getMessage());
                if ($e->status >= 400 && $e->status < 500 && strpos($message, 'ip') === false && strpos($message, 'node') === false) {
                    throw $e;
                }
            }
        }

        throw $lastError ?? new ApiException('No VM node could take this VDS.');
    }

    /**
     * Poll the async creation task for up to vds_wait_seconds (default 60). A task that
     * is still running counts as success: the VDS appears in the panel when it finishes.
     *
     * @param array{id:int, uuid:string, username:string, created:bool} $user
     *
     * @return array{status:string, type:string, id:string, username:string, ip?:string}
     */
    private function waitForVds(string $creationId, array $user): array
    {
        $wait = max(0, (int) $this->spec->advanced('vds_wait_seconds', '60'));
        $deadline = time() + $wait;
        do {
            try {
                $status = $this->api->get('/api/admin/vm-instances/creation-status/' . rawurlencode($creationId));
            } catch (ApiException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
                // Task record gone: the instance either exists by external id or creation never happened.
                $found = $this->find();
                if ($found !== null && !isset($found['pending'])) {
                    return ['status' => 'created', 'type' => ProductSpec::TYPE_VDS, 'id' => $found['id'], 'username' => $user['username']] + $this->ipOf($found);
                }
                throw new ApiException('The VDS creation task ' . $creationId . ' disappeared; check the FeatherPanel VDS task log.');
            }
            $state = (string) ($status['status'] ?? '');
            if ($state === 'active' || $state === 'completed') {
                $instance = $status['instance'] ?? [];

                return ['status' => 'created', 'type' => ProductSpec::TYPE_VDS, 'id' => (string) ($instance['id'] ?? ''), 'username' => $user['username'], 'ip' => (string) ($instance['ip_address'] ?? '')];
            }
            if ($state === 'failed') {
                throw new ApiException('VDS creation failed: ' . (string) ($status['error'] ?? 'see the FeatherPanel VDS task log'));
            }
            if (time() >= $deadline) {
                break;
            }
            call_user_func($this->sleep, 3);
        } while (true);

        $this->notes[] = 'VDS creation task ' . $creationId . ' is still running.';

        return ['status' => 'pending', 'type' => ProductSpec::TYPE_VDS, 'id' => '', 'username' => $user['username']];
    }

    private function vdsHostname(): string
    {
        $domain = strtolower(trim((string) ($this->params['domain'] ?? '')));
        if ($domain !== '' && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $domain)) {
            return $domain;
        }

        return 'vds-' . (int) ($this->params['serviceid'] ?? 0);
    }

    /**
     * @param array{id:int, uuid:string, username:string, created:bool} $user
     *
     * @return array{status:string, type:string, id:string, username:string, ip?:string}
     */
    private function createWebSpace(array $user): array
    {
        $s = $this->spec;
        $plateId = $s->int('template_id');
        $nodes = $s->ids('node_id');
        if ($plateId <= 0 || $nodes === []) {
            throw new ApiException('Set the Web Node ID and the WebPlate ID on the product.');
        }
        $domain = strtolower(trim((string) ($this->params['domain'] ?? '')));
        if ($domain === '') {
            throw new ApiException('Web hosting needs a domain on the service.');
        }

        $payload = [
            'name' => $this->serverName(),
            'webplate_id' => $plateId,
            'owner_id' => $user['id'],
            'domains' => [$domain],
            'ssl' => $s->bool('ssl', true),
            'external_id' => $this->externalId(),
        ];
        if ($s->int('hosting_package_id') > 0) {
            $payload['hosting_package_id'] = $s->int('hosting_package_id');
        }
        // Explicit limits override the hosting package.
        foreach (['disk' => 'disk', 'cpu' => 'cpu_limit', 'memory' => 'memory_limit', 'bandwidth' => 'bandwidth_limit_gb', 'databases' => 'database_limit', 'mailboxes' => 'mailbox_limit'] as $key => $field) {
            if ($s->string($key) !== '') {
                $payload[$field] = $s->int($key);
            }
        }
        if ($s->advanced('document_root') !== '') {
            $payload['document_root'] = $s->advanced('document_root');
        }

        $lastError = null;
        foreach ($nodes as $nodeId) {
            try {
                $created = $this->api->put('/api/admin/webspaces', $payload + ['web_node_id' => $nodeId]);
                $space = $created['webspace'] ?? $created;

                return ['status' => 'created', 'type' => ProductSpec::TYPE_WEB, 'id' => (string) ($space['uuid'] ?? ''), 'username' => $user['username']];
            } catch (ApiException $e) {
                $lastError = $e;
                if ($e->errorCode === 'EXTERNAL_ID_IN_USE' || ($e->status === 503 && $this->find() !== null)) {
                    // Duplicate, or the row was saved but the web node did not take it yet.
                    $found = $this->find();
                    if ($found !== null) {
                        return $this->finishExisting($found, $user);
                    }
                }
                if ($e->status >= 400 && $e->status < 500 && strpos(strtolower($e->getMessage()), 'node') === false) {
                    throw $e;
                }
            }
        }

        throw $lastError ?? new ApiException('No web node could take this WebSpace.');
    }

    /**
     * @param array{type:string, id:string, data:array<string, mixed>} $found
     *
     * @return array{ip?:string}
     */
    private function ipOf(array $found): array
    {
        if ($found['type'] === ProductSpec::TYPE_VDS && !empty($found['data']['ip_address'])) {
            return ['ip' => (string) $found['data']['ip_address']];
        }

        return [];
    }

    // ---------------------------------------------------------------------
    // Suspend / unsuspend / terminate
    // ---------------------------------------------------------------------

    public function suspend(string $reason = ''): string
    {
        $found = $this->require();
        $reason = trim($reason);
        if (strlen($reason) < 3) {
            $reason = $this->spec->advanced('suspend_reason', 'Suspended by billing');
        }
        if ($this->isSuspended($found)) {
            return 'already suspended';
        }

        $this->api->post($this->basePath($found) . '/suspend', ['reason' => substr($reason, 0, 500)]);

        return 'suspended';
    }

    public function unsuspend(): string
    {
        $found = $this->require();
        if (!$this->isSuspended($found)) {
            return 'not suspended';
        }
        $body = $found['type'] === ProductSpec::TYPE_WEB ? [] : ['reason' => 'Unsuspended by billing'];
        $this->api->post($this->basePath($found) . '/unsuspend', $body);

        return 'unsuspended';
    }

    public function terminate(): string
    {
        $found = $this->find();
        if ($found === null) {
            return 'already gone';
        }
        if (isset($found['pending'])) {
            throw new ApiException('The VDS is still being created; terminate it once creation has finished.', 409);
        }
        try {
            $this->api->delete($this->basePath($found));
        } catch (ApiException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
        }

        return 'deleted';
    }

    /**
     * @param array{type:string, id:string, data:array<string, mixed>} $found
     */
    private function isSuspended(array $found): bool
    {
        $data = $found['data'];
        if ($found['type'] === ProductSpec::TYPE_WEB) {
            return ($data['status'] ?? '') === 'suspended';
        }

        return !empty($data['suspended']) && (string) $data['suspended'] !== 'false';
    }

    /**
     * @param array{type:string, id:string, data:array<string, mixed>} $found
     */
    private function basePath(array $found): string
    {
        switch ($found['type']) {
            case ProductSpec::TYPE_VDS:
                return '/api/admin/vm-instances/' . (int) $found['id'];
            case ProductSpec::TYPE_WEB:
                return '/api/admin/webspaces/' . rawurlencode($found['id']);
            default:
                return '/api/admin/servers/' . (int) $found['id'];
        }
    }

    // ---------------------------------------------------------------------
    // Change package / password
    // ---------------------------------------------------------------------

    /**
     * Apply the (new) product limits to the existing object.
     *
     * @return list<string> what changed
     */
    public function changePackage(): array
    {
        $found = $this->require();
        $s = $this->spec;
        $data = $found['data'];
        $changes = [];

        if ($found['type'] === ProductSpec::TYPE_GAME) {
            $patch = [];
            foreach (['memory' => 'memory', 'swap' => 'swap', 'disk' => 'disk', 'io' => 'io', 'cpu' => 'cpu', 'databases' => 'database_limit', 'backups' => 'backup_limit', 'allocations' => 'allocation_limit'] as $key => $field) {
                if ($s->string($key) === '') {
                    continue;
                }
                $value = $s->int($key);
                if ($field === 'allocation_limit') {
                    $value = max(1, $value);
                }
                if ((int) ($data[$field] ?? -1) !== $value) {
                    $patch[$field] = $value;
                }
            }
            if ($s->string('image') !== '' && $s->string('image') !== (string) ($data['image'] ?? '')) {
                $patch['image'] = $s->string('image');
            }
            if ((int) ($data['spell_id'] ?? 0) !== $s->int('template_id') && $s->int('template_id') > 0) {
                $this->notes[] = 'The new product uses another spell; FeatherPanel keeps the current spell (change it in the panel to reinstall).';
            }
            if ($patch !== []) {
                $this->api->patch($this->basePath($found), $patch);
                $changes = array_keys($patch);
            }

            return $changes;
        }

        if ($found['type'] === ProductSpec::TYPE_VDS) {
            $patch = [];
            foreach (['memory' => 'memory', 'cpu' => 'cores', 'sockets' => 'cpus', 'backups' => 'backup_limit', 'bandwidth' => 'bandwidth_limit_gb'] as $key => $field) {
                if ($s->string($key) === '') {
                    continue;
                }
                $value = $s->int($key);
                if ($field === 'cores' || $field === 'cpus') {
                    $value = max(1, $value);
                }
                if ((int) ($data[$field] ?? -1) !== $value) {
                    $patch[$field] = $value;
                }
            }
            if ($patch !== []) {
                $this->api->patch($this->basePath($found), $patch);
                $changes = array_keys($patch);
            }
            $disk = $s->int('disk');
            $current = (int) ($data['disk_gb'] ?? 0);
            if ($disk > $current && $current > 0) {
                $key = $s->advanced('disk_key', ($data['vm_type'] ?? 'qemu') === 'lxc' ? 'rootfs' : 'scsi0');
                $this->api->post($this->basePath($found) . '/resize-disk', ['disk' => $key, 'size' => '+' . ($disk - $current) . 'G']);
                $changes[] = 'disk';
            } elseif ($disk > 0 && $disk < $current) {
                $this->notes[] = 'Disks cannot shrink; the VDS keeps ' . $current . ' GB.';
            }

            return $changes;
        }

        // WebSpace: switching the hosting package re-applies its limits; explicit limits win.
        $patch = [];
        if ($s->int('hosting_package_id') > 0 && (int) ($data['hosting_package_id'] ?? 0) !== $s->int('hosting_package_id')) {
            $patch['hosting_package_id'] = $s->int('hosting_package_id');
        }
        foreach (['disk' => 'disk', 'cpu' => 'cpu_limit', 'memory' => 'memory_limit', 'bandwidth' => 'bandwidth_limit_gb', 'databases' => 'database_limit', 'mailboxes' => 'mailbox_limit'] as $key => $field) {
            if ($s->string($key) !== '' && (int) ($data[$field] ?? -1) !== $s->int($key)) {
                $patch[$field] = $s->int($key);
            }
        }
        if ($patch !== []) {
            $this->api->patch($this->basePath($found), $patch);
            $changes = array_keys($patch);
        }

        return $changes;
    }

    public function changePassword(string $password): void
    {
        if (strlen($password) < 8) {
            throw new ApiException('FeatherPanel passwords need at least 8 characters.');
        }
        $user = $this->linkedUser();
        $this->api->patch('/api/admin/users/' . rawurlencode((string) $user['uuid']), ['password' => $password]);
    }

    /**
     * The panel account linked to this WHMCS client (must be a plain user role).
     *
     * @return array<string, mixed>
     */
    private function linkedUser(): array
    {
        $clientId = (int) ($this->params['userid'] ?? 0);
        $mapped = $this->users->find($clientId, $this->api->baseUrl());
        if ($mapped === null) {
            throw new ApiException('This WHMCS client is not linked to a FeatherPanel account yet (run Create first).', 404);
        }
        $data = $this->api->get('/api/admin/users/' . rawurlencode($mapped['panel_uuid']));
        $user = $data['user'] ?? $data;
        if (!$this->roleAllowed($user)) {
            throw new ApiException('The linked FeatherPanel account has a staff role; password changes and single sign-on are disabled for it.', 403);
        }

        return $user;
    }

    // ---------------------------------------------------------------------
    // Client area / admin
    // ---------------------------------------------------------------------

    /**
     * One-time login link that lands on this service's page in FeatherPanel.
     */
    public function loginUrl(): string
    {
        $found = $this->require();
        $user = $this->linkedUser();
        $owner = $found['type'] === ProductSpec::TYPE_VDS ? (string) ($found['data']['user_uuid'] ?? '') : (string) ($found['data']['owner_id'] ?? '');
        $expected = $found['type'] === ProductSpec::TYPE_VDS ? (string) $user['uuid'] : (string) $user['id'];
        if ($owner !== $expected) {
            throw new ApiException('This service belongs to another FeatherPanel account.', 403);
        }

        $token = $this->api->post('/api/admin/users/' . rawurlencode((string) $user['uuid']) . '/sso-token', ['expires_in' => 120]);
        $redirect = $this->panelPath($found);

        return $this->api->baseUrl() . '/auth/login?sso_token=' . rawurlencode((string) ($token['token'] ?? '')) . '&redirect=' . rawurlencode($redirect);
    }

    /**
     * @param array{type:string, id:string, data:array<string, mixed>} $found
     */
    public function panelPath(array $found): string
    {
        switch ($found['type']) {
            case ProductSpec::TYPE_VDS:
                return '/vds/' . (int) $found['id'];
            case ProductSpec::TYPE_WEB:
                return '/webspace/' . (string) ($found['data']['uuidShort'] ?? substr($found['id'], 0, 8));
            default:
                return '/server/' . (string) ($found['data']['uuidShort'] ?? '');
        }
    }

    /**
     * Status summary for the client area and admin service tab.
     *
     * @return array<string, string>
     */
    public function summary(): array
    {
        $found = $this->find();
        if ($found === null) {
            return ['state' => 'not provisioned', 'external_id' => $this->externalId()];
        }
        if (isset($found['pending'])) {
            return ['state' => 'creating', 'external_id' => $this->externalId(), 'task' => $found['pending']];
        }
        $d = $found['data'];
        $out = [
            'external_id' => $this->externalId(),
            'type' => $found['type'],
            'id' => $found['id'],
            'name' => (string) ($d['name'] ?? $d['hostname'] ?? ''),
            'state' => $this->isSuspended($found) ? 'suspended' : (string) ($d['status'] ?? ''),
            'panel_url' => $this->api->baseUrl() . $this->panelPath($found),
        ];
        if ($found['type'] === ProductSpec::TYPE_VDS) {
            $out += ['ip' => (string) ($d['ip_address'] ?? ''), 'memory' => $d['memory'] . ' MB', 'cpu' => ((int) $d['cpus'] * (int) $d['cores']) . ' vCPU', 'disk' => $d['disk_gb'] . ' GB'];
        } elseif ($found['type'] === ProductSpec::TYPE_WEB) {
            $out += ['domains' => implode(', ', (array) ($d['domains'] ?? [])), 'disk' => $d['disk'] . ' MB', 'memory' => $d['memory_limit'] . ' MB', 'cpu' => $d['cpu_limit'] . '%'];
        } else {
            $out += ['memory' => $d['memory'] . ' MB', 'disk' => $d['disk'] . ' MB', 'cpu' => $d['cpu'] . '%'];
        }

        return $out;
    }

    /**
     * Check the key works and the panel has every lookup this module needs.
     */
    public function testConnection(): void
    {
        $this->api->get('/api/admin/users', ['limit' => 1]);
        $probe = rawurlencode('whmcs-connection-test-' . bin2hex(random_bytes(4)));
        foreach (['servers', 'vm-instances', 'webspaces'] as $kind) {
            try {
                $this->api->get('/api/admin/' . $kind . '/external/' . $probe);
            } catch (ApiException $e) {
                if ($e->errorCode === 'API_ROUTE_NOT_FOUND') {
                    throw new ApiException('FeatherPanel is missing /api/admin/' . $kind . '/external/{id}. Update FeatherPanel to v1.5.6 or newer.');
                }
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }
    }
}
