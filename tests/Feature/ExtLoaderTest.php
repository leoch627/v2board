<?php

namespace Tests\Feature;

use Tests\DatabaseTestCase;

class ExtLoaderTest extends DatabaseTestCase
{
    public function testAdminPageIncludesExtensionLayer()
    {
        $html = $this->get('/' . $this->adminPath())->assertOk()->getContent();
        $this->assertStringContainsString('/assets/ext/ext-core.js', $html);
        $this->assertStringContainsString('/assets/ext/admin/00-welcome.js', $html);
        $this->assertStringContainsString('"mode":"admin"', $html);
        // extension layer must load before the compiled bundle so fetch hooks apply
        $this->assertLessThan(strpos($html, '/assets/admin/umi.js'), strpos($html, '/assets/ext/ext-core.js'));
    }

    public function testUserThemeIncludesExtensionLayer()
    {
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('/assets/ext/ext-core.js', $html);
        $this->assertStringContainsString('"mode":"user"', $html);
        $this->assertStringContainsString('"apiBase":"/api/v1"', $html);
        $this->assertLessThan(strpos($html, '/assets/umi.js'), strpos($html, '/assets/ext/ext-core.js'));
    }
}
