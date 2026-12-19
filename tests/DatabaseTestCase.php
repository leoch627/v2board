<?php

namespace Tests;

use App\Models\User;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Base class for tests that need the real MySQL schema.
 *
 * The schema is built once per PHPUnit process from database/install.sql
 * (DB name from DB_DATABASE, default v2board_test). Each test runs in a
 * transaction that is rolled back afterwards.
 *
 * Run e.g.:  DB_DATABASE=v2board_test_mine vendor/bin/phpunit
 */
abstract class DatabaseTestCase extends TestCase
{
    use DatabaseTransactions;

    private static $schemaLoaded = [];

    protected function setUpTraits()
    {
        // build the schema before DatabaseTransactions opens the per-test transaction
        $this->ensureSchema();
        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.app_url' => 'http://localhost']);
    }

    private function ensureSchema(): void
    {
        $database = config('database.connections.mysql.database');
        if (isset(self::$schemaLoaded[$database])) {
            return;
        }
        $config = config('database.connections.mysql');
        $pdo = new \PDO(
            "mysql:host={$config['host']};port={$config['port']}",
            $config['username'],
            $config['password']
        );
        $pdo->exec("DROP DATABASE IF EXISTS `{$database}`");
        $pdo->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        DB::purge('mysql');
        DB::reconnect('mysql');
        $sql = file_get_contents(base_path('database/install.sql'));
        $statements = preg_split('/;\s*\n/', $sql);
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement === '') continue;
            DB::unprepared($statement);
        }
        \App\Utils\ExtSchema::apply(true);
        \App\Utils\ExtSchema::apply(true); // second run proves database/ext/*.sql is idempotent
        self::$schemaLoaded[$database] = true;
    }

    protected function createUser(array $attributes = []): User
    {
        $user = new User();
        $user->email = $attributes['email'] ?? ('u' . uniqid() . '@example.com');
        $user->password = password_hash($attributes['password'] ?? 'password123', PASSWORD_DEFAULT);
        $user->uuid = $attributes['uuid'] ?? \App\Utils\Helper::guid(true);
        $user->token = $attributes['token'] ?? \App\Utils\Helper::guid();
        unset($attributes['email'], $attributes['password'], $attributes['uuid'], $attributes['token']);
        foreach ($attributes as $key => $value) {
            $user->{$key} = $value;
        }
        $user->save();
        return $user->fresh();
    }

    protected function createAdmin(array $attributes = []): User
    {
        return $this->createUser(array_merge(['is_admin' => 1], $attributes));
    }

    /** Returns an auth_data JWT for the given user (valid for user/admin middleware). */
    protected function authData(User $user): string
    {
        $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $data = (new AuthService($user))->generateAuthData($request);
        return $data['auth_data'];
    }

    protected function adminPath(): string
    {
        return config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
    }

    /** Headers for an authenticated request as $user. */
    protected function asUser(User $user): array
    {
        return ['Authorization' => $this->authData($user)];
    }
}
