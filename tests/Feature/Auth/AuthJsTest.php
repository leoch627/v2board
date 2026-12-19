<?php

namespace Tests\Feature\Auth;

use Tests\DatabaseTestCase;

/** Runs the node harness for the 40-auth.js fetch hooks (skipped when node is not installed). */
class AuthJsTest extends DatabaseTestCase
{
    public function testFetchHooks()
    {
        $node = trim((string)shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('node is not installed');
        }
        $output = [];
        exec(escapeshellarg($node) . ' ' . escapeshellarg(base_path('tests/js/auth-hooks.js')) . ' 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
    }

    public function testModulesAreLoaded()
    {
        $this->assertStringContainsString('/assets/ext/user/40-auth.js', $this->get('/')->getContent());
        $this->assertStringContainsString('/assets/ext/admin/40-auth.js', $this->get('/' . $this->adminPath())->getContent());
    }
}
