<?php

namespace Tests\Feature\V2node;

use App\Ext\Settings\V2nodeSettings;
use App\Ext\V2node\DeployCommand;
use Tests\TestCase;

class V2nodeDeployTest extends TestCase
{
    const SCRIPT = 'https://raw.githubusercontent.com/leoch627/v2node/main/script/deploy.sh';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'v2board.server_token' => 'tok-123456', 'v2board.server_api_url' => null, 'v2board.app_url' => 'https://panel.test',
            'v2node' => array_merge(require base_path('config/v2node.php'), [
                'deploy_source' => null, 'api_host' => null, 'audit_mode' => 'off', 'audit_token' => null,
            ]),
        ]);
    }

    public function testAuditIsOffUnlessFullyConfigured()
    {
        $this->assertSame([], V2nodeSettings::nodeConfig());
        config(['v2node.audit_mode' => 'on']);
        $this->assertSame([], V2nodeSettings::nodeConfig()); // 没有 token
        config(['v2node.audit_token' => 'secret', 'v2node.audit_interval' => '5', 'v2node.audit_max_dests' => '']);
        $this->assertSame(['audit' => [
            'enable' => true,
            'endpoint' => 'https://analyze.starrails.de/api/ingest/node',
            'token' => 'secret',
            'interval' => 10,
            'max_dests_per_user' => 50,
        ]], V2nodeSettings::nodeConfig());
        config(['v2node.audit_mode' => 'force_off']);
        $this->assertSame(['audit' => ['enable' => false]], V2nodeSettings::nodeConfig());
    }

    public function testCommand()
    {
        $base = 'bash <(curl -fsSL ' . self::SCRIPT . ") --api-host 'https://panel.test' --node-id 7 --api-key ";
        $this->assertSame($base . "'tok-123456'", DeployCommand::install(7));
        config(['v2node.audit_token' => 'secret', 'v2board.server_token' => "a'b!"]);
        $this->assertSame($base . "'a'\\''b!' --audit-token 'secret'", DeployCommand::install(7));
        $this->assertSame([], V2nodeSettings::nodeConfig()); // 只填 token 不会改动现有节点的配置
        config(['v2node.audit_endpoint' => 'https://a.test/x']);
        $this->assertStringEndsWith("--audit-token 'secret' --audit-endpoint 'https://a.test/x'", DeployCommand::install(7));
    }

    public function testNodeListCommand()
    {
        $nodes = [['id' => 1, 'parent_id' => null], ['id' => 2, 'parent_id' => '1'], ['id' => 3, 'parent_id' => 99]];
        $this->assertStringContainsString('--node-id 1 ', DeployCommand::forNode($nodes[0], $nodes));
        $this->assertStringContainsString('--node-id 1 ', DeployCommand::forNode($nodes[1], $nodes)); // 子节点用父节点 ID
        $this->assertStringContainsString('--node-id 3 ', DeployCommand::forNode($nodes[2], $nodes)); // 父节点已删除
        config(['v2node.deploy_source' => 'off']);
        $this->assertNull(DeployCommand::forNode($nodes[0], $nodes)); // 保留上游命令
    }
}
