<?php

namespace Tests\Feature\V2node;

use App\Ext\Settings\V2nodeSettings;
use App\Ext\V2node\DeployCommand;
use App\Models\ServerV2node;
use App\Utils\ExtSettings;
use Illuminate\Validation\ValidationException;
use Tests\DatabaseTestCase;

class V2nodeDeployTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['v2board.server_token' => 'tok-123456', 'v2board.server_api_url' => null, 'v2board.app_url' => 'https://panel.test']);
        foreach (array_keys(V2nodeSettings::DEFAULTS) as $key) {
            config(['v2board.' . $key => null]);
        }
    }

    private function node(array $attrs = []): ServerV2node
    {
        $n = new ServerV2node();
        foreach (array_merge([
            'group_id' => ['1'], 'name' => 'hk', 'host' => 'hk.test', 'port' => '443', 'server_port' => 443,
            'rate' => '1', 'protocol' => 'vless', 'tls' => 0, 'network' => 'tcp', 'up_mbps' => 0, 'down_mbps' => 0,
            'show' => 1,
        ], $attrs) as $k => $v) {
            $n->{$k} = $v;
        }
        $n->save();
        return $n->fresh();
    }

    private function nodeConfig(int $id): array
    {
        $res = $this->get('/api/v2/server/config?token=tok-123456&node_id=' . $id);
        $res->assertOk();
        return json_decode($res->getContent(), true);
    }

    public function testSettingsGroupRegistered()
    {
        $groups = collect(ExtSettings::fetch())->keyBy('group');
        $fields = $groups['v2node']['fields'];
        $this->assertArrayHasKey('v2node_audit_mode', $fields);
        $this->assertSame('off', V2nodeSettings::value('v2node_audit_mode'));
        $this->assertSame('', $fields['v2node_audit_token']['value']); // secrets never sent back
        $this->expectException(ValidationException::class);
        ExtSettings::save(['v2node_audit_mode' => 'maybe']);
    }

    public function testAuditNotSentByDefault()
    {
        $n = $this->node();
        $this->assertArrayNotHasKey('audit', $this->nodeConfig($n->id));
    }

    public function testAuditDeliveredWhenOn()
    {
        ExtSettings::save(['v2node_audit_mode' => 'on', 'v2node_audit_token' => 'audit-secret', 'v2node_audit_interval' => 30]);
        $n = $this->node();
        $audit = $this->nodeConfig($n->id)['audit'];
        $this->assertSame([
            'enable' => true,
            'endpoint' => V2nodeSettings::DEFAULT_AUDIT_ENDPOINT,
            'token' => 'audit-secret',
            'interval' => 30,
            'max_dests_per_user' => 50,
        ], $audit);
    }

    public function testAuditOnWithoutTokenIsNotSent()
    {
        ExtSettings::save(['v2node_audit_mode' => 'on']);
        $this->assertNull(V2nodeSettings::auditPayload());
    }

    public function testForceOff()
    {
        ExtSettings::save(['v2node_audit_mode' => 'force_off', 'v2node_audit_token' => 'x']);
        $n = $this->node();
        $this->assertSame(['enable' => false], $this->nodeConfig($n->id)['audit']);
    }

    public function testInstallCommandFromPanel()
    {
        $cmd = DeployCommand::install([3]);
        $base = 'https://panel.test/api/v1/guest/v2node';
        $this->assertStringStartsWith("(curl -fsSL --connect-timeout 10 -m 60 '{$base}/deploy.sh' -o /root/v2node-deploy.sh || (U='https://raw.", $cmd);
        $this->assertStringEndsWith("--node-id 3 --pkg-base '{$base}'", $cmd);
        $this->assertStringNotContainsString("\n", $cmd);
        foreach (['v2node_api_host' => 'http://panel.test', 'v2node_deploy_script_url' => 'https://dl.example.com/deploy.sh', 'v2node_deploy_source' => 'github'] as $key => $value) {
            config(['v2board.' . $key => $value]);
            $this->assertStringNotContainsString('--pkg-base', DeployCommand::install([3]), $key);
            config(['v2board.' . $key => null]);
        }
    }

    public function testPageCommandMatchesServerCommand()
    {
        if (!trim((string)shell_exec('command -v node'))) {
            $this->markTestSkipped('node not installed');
        }
        $admin = $this->createAdmin();
        $js = 'global.window={};require(process.argv[1]);const i=JSON.parse(process.argv[2]);process.stdout.write(window.__v2nodeDeployBuild.installCommand(i,[{id:3},{id:5}]))';
        foreach ([[], ['v2node_deploy_source' => 'github'], ['v2node_gh_proxy' => 'https://m.test/'], ['v2node_api_host' => 'http://p.test']] as $set) {
            foreach ($set as $k => $v) config(['v2board.' . $k => $v]);
            $info = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/v2node/deploy', $this->asUser($admin))->assertOk()->json('data');
            $out = shell_exec('node -e ' . escapeshellarg($js) . ' ' . escapeshellarg(public_path('assets/ext/admin/72-v2node-deploy.js')) . ' ' . escapeshellarg(json_encode($info)));
            $this->assertSame(DeployCommand::install([3, 5]), $out);
            foreach ($set as $k => $v) config(['v2board.' . $k => null]);
        }
    }

    public function testInstallCommandFromGithub()
    {
        config(['v2board.v2node_deploy_source' => 'github']);
        // 没填加速前缀：命令自己检测国家，国内走 gh-proxy.com
        $cmd = DeployCommand::install([3, 5, 3]);
        $this->assertStringStartsWith("(U='https://raw.githubusercontent.com/leoch627/v2node/main/script/deploy.sh'; M=https://gh-proxy.com/; ", $cmd);
        $this->assertStringEndsWith("-o /root/v2node-deploy.sh) && bash /root/v2node-deploy.sh --api-host 'https://panel.test' --api-key 'tok-123456' --node-id 3,5", $cmd);
        $this->assertStringNotContainsString('--gh-proxy', $cmd);
        $this->assertStringNotContainsString("\n", $cmd);
        // 非 GitHub 的脚本地址不加镜像
        config(['v2board.v2node_deploy_script_url' => 'https://dl.example.com/deploy.sh']);
        $this->assertStringStartsWith("curl -fsSL 'https://dl.example.com/deploy.sh' -o /root/v2node-deploy.sh && bash ", DeployCommand::install([3]));
        config(['v2board.v2node_deploy_script_url' => null]);
        config(['v2board.server_token' => "a'b", 'v2board.v2node_api_host' => 'https://node-api.test/', 'v2board.v2node_gh_proxy' => 'https://gh-proxy.com/']);
        $this->assertSame(
            "curl -fsSL 'https://gh-proxy.com/https://raw.githubusercontent.com/leoch627/v2node/main/script/deploy.sh' -o /root/v2node-deploy.sh && bash /root/v2node-deploy.sh --api-host 'https://node-api.test' --api-key 'a'\\''b' --node-id 7 --gh-proxy 'https://gh-proxy.com/'",
            DeployCommand::install([7])
        );
    }

    public function testAdminNodeListUsesForkScriptAndParentId()
    {
        $parent = $this->node();
        $child = $this->node(['name' => 'hk-child', 'parent_id' => $parent->id]);
        $admin = $this->createAdmin();
        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/server/manage/getNodes', $this->asUser($admin))->assertOk();
        $nodes = collect($res->json('data'))->where('type', 'v2node')->keyBy('id');
        $this->assertStringContainsString('leoch627/v2node/main/script/deploy.sh', $nodes[$child->id]['install_command']);
        $this->assertStringContainsString('--node-id ' . $parent->id . ' --pkg-base ', $nodes[$child->id]['install_command']);

        // 父节点删除后，子节点按独立节点用自己的 ID
        $parent->delete();
        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/server/manage/getNodes', $this->asUser($admin))->assertOk();
        $nodes = collect($res->json('data'))->where('type', 'v2node')->keyBy('id');
        $this->assertStringContainsString('--node-id ' . $child->id . ' --pkg-base ', $nodes[$child->id]['install_command']);
        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/v2node/deploy', $this->asUser($admin))->assertOk();
        $this->assertNull($res->json('data.nodes.0.parent_id'));
    }

    public function testDeployEndpoint()
    {
        $parent = $this->node();
        $admin = $this->createAdmin();
        $res = $this->getJson('/api/v1/' . $this->adminPath() . '/ext/v2node/deploy', $this->asUser($admin))->assertOk();
        $this->assertSame('https://panel.test', $res->json('data.api_host'));
        $this->assertSame('tok-123456', $res->json('data.api_key'));
        $this->assertSame('off', $res->json('data.audit.mode'));
        $this->assertFalse($res->json('data.audit.has_token'));
        $this->assertSame($parent->id, $res->json('data.nodes.0.id'));
        $this->get('/api/v1/' . $this->adminPath() . '/ext/v2node/deploy')->assertStatus(403);
    }
}
