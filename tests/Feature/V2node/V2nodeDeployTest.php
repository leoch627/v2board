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
                'deploy_source' => 'panel', 'api_host' => null, 'gh_proxy' => null, 'audit_mode' => 'off', 'audit_token' => null,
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

    public function testCommandDownloadsFromPanelFirst()
    {
        $base = 'https://panel.test/api/v1/guest/v2node';
        $cmd = DeployCommand::install([3]);
        $this->assertStringStartsWith("(curl -fsSL --connect-timeout 10 -m 60 '{$base}/deploy.sh' -o /root/v2node-deploy.sh || (U='" . self::SCRIPT, $cmd);
        $this->assertStringEndsWith("--api-host 'https://panel.test' --api-key 'tok-123456' --node-id 3 --pkg-base '{$base}'", $cmd);
        $this->assertStringNotContainsString("\n", $cmd);
        foreach (['v2node.api_host' => 'http://panel.test', 'v2node.deploy_source' => 'github'] as $key => $value) {
            $old = config($key);
            config([$key => $value]);
            $this->assertStringNotContainsString('--pkg-base', DeployCommand::install([3]), $key);
            config([$key => $old]);
        }
    }

    public function testFixedProxyAndQuoting()
    {
        config(['v2node.deploy_source' => 'github', 'v2node.gh_proxy' => 'https://m.test', 'v2board.server_token' => "a'b"]);
        $this->assertSame(
            "curl -fsSL 'https://m.test/" . self::SCRIPT . "' -o /root/v2node-deploy.sh && bash /root/v2node-deploy.sh --api-host 'https://panel.test' --api-key 'a'\\''b' --node-id 7 --gh-proxy 'https://m.test/'",
            DeployCommand::install([7])
        );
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
