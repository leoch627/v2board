<?php

namespace Tests\Feature\Nodes;

use App\Ext\Nodes\NodeRegistry;
use App\Models\ServerShadowsocks;
use App\Models\ServerTrojan;
use App\Models\ServerVless;
use App\Models\ServerVmess;
use Tests\DatabaseTestCase;

class NodeBulkTest extends DatabaseTestCase
{
    use NodeFixtures;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createAdmin();
    }

    private function url(string $action): string
    {
        return '/api/v1/' . $this->adminPath() . '/ext/nodes/' . $action;
    }

    private function adminPost(string $action, array $data)
    {
        return $this->postJson($this->url($action), $data, $this->asUser($this->admin));
    }

    public function testBulkGroupsRateShowTagsAcrossTypes()
    {
        $g1 = $this->group();
        $g2 = $this->group();
        $vless = $this->makeNode('vless', ['_group' => $g1->id, 'tags' => ['hk']]);
        $ss = $this->makeNode('shadowsocks', ['_group' => $g1->id]);
        $v2node = $this->makeNode('v2node', ['_group' => $g1->id, 'show' => 0]);
        $untouched = $this->makeNode('trojan', ['_group' => $g1->id]);

        $nodes = ['vless:' . $vless->id, 'shadowsocks:' . $ss->id, 'v2node:' . $v2node->id];
        $res = $this->adminPost('bulk-update', [
            'nodes' => $nodes,
            'group_mode' => 'add', 'group_ids' => [$g2->id],
            'rate' => '1.5', 'show' => 1,
            'tags_mode' => 'add', 'tags' => ['premium', 'hk'],
        ])->assertOk();
        $this->assertSame(3, $res->json('data.updated'));
        $vless->refresh();
        $this->assertSame([(string)$g1->id, (string)$g2->id], $vless->group_id);
        $this->assertSame('1.5', $vless->rate);
        $this->assertSame(['hk', 'premium'], $vless->tags);
        $this->assertSame(1, (int)$v2node->fresh()->show);
        $this->assertSame([(string)$g1->id, (string)$g2->id], $ss->fresh()->group_id);
        $this->assertSame('1', $untouched->fresh()->rate);

        $this->adminPost('bulk-update', ['nodes' => $nodes, 'group_mode' => 'remove', 'group_ids' => [$g1->id], 'tags_mode' => 'remove', 'tags' => ['hk']])->assertOk();
        $this->assertSame([(string)$g2->id], $vless->fresh()->group_id);
        $this->assertSame(['premium'], $vless->fresh()->tags);

        // removing the last group is refused per node
        $res = $this->adminPost('bulk-update', ['nodes' => $nodes, 'group_mode' => 'remove', 'group_ids' => [$g2->id]])->assertOk();
        $this->assertSame(0, $res->json('data.updated'));
        $this->assertCount(3, $res->json('data.skipped'));
        $this->assertSame([(string)$g2->id], $vless->fresh()->group_id);

        $this->adminPost('bulk-update', ['nodes' => $nodes, 'group_mode' => 'set', 'group_ids' => [$g1->id]])->assertOk();
        $this->assertSame([(string)$g1->id], $ss->fresh()->group_id);
    }

    public function testBulkTlsFieldsMapPerType()
    {
        $vmess = $this->makeNode('vmess', ['tlsSettings' => ['allowInsecure' => 0]]);
        $vless = $this->makeNode('vless', ['tls' => 1, 'tls_settings' => ['server_name' => 'old.example.com', 'fingerprint' => 'chrome']]);
        $trojan = $this->makeNode('trojan');
        $hy = $this->makeNode('hysteria');
        $ss = $this->makeNode('shadowsocks');
        $res = $this->adminPost('bulk-update', [
            'nodes' => ['vmess:' . $vmess->id, 'vless:' . $vless->id, 'trojan:' . $trojan->id, 'hysteria:' . $hy->id, 'shadowsocks:' . $ss->id, 'tuic:999999'],
            'tls' => 1, 'server_name' => 'new.example.com', 'insecure' => 1,
        ])->assertOk();
        $this->assertSame(4, $res->json('data.updated'));
        $this->assertSame(['tuic:999999'], $res->json('data.not_found'));
        $skipped = collect($res->json('data.skipped'))->keyBy('node');
        $this->assertSame(['tls', 'server_name', 'insecure'], $skipped['shadowsocks:' . $ss->id]['fields']);
        $this->assertSame(['tls'], $skipped['trojan:' . $trojan->id]['fields']);

        $vmess->refresh();
        $this->assertSame(1, (int)$vmess->tls);
        $this->assertSame(['allowInsecure' => 1, 'serverName' => 'new.example.com'], $vmess->tlsSettings);
        $vless->refresh();
        $this->assertSame('new.example.com', $vless->tls_settings['server_name']);
        $this->assertSame('chrome', $vless->tls_settings['fingerprint']);
        $this->assertSame(1, $vless->tls_settings['allow_insecure']);
        $this->assertSame('new.example.com', $trojan->fresh()->server_name);
        $this->assertSame(1, (int)$trojan->fresh()->allow_insecure);
        $this->assertSame(1, (int)$hy->fresh()->insecure);

        // clearing SNI
        $this->adminPost('bulk-update', ['nodes' => ['vless:' . $vless->id, 'trojan:' . $trojan->id], 'server_name' => ''])->assertOk();
        $this->assertArrayNotHasKey('server_name', $vless->fresh()->tls_settings);
        $this->assertNull($trojan->fresh()->server_name);
    }

    public function testBulkValidation()
    {
        $node = $this->makeNode('vless');
        $this->adminPost('bulk-update', ['nodes' => [], 'rate' => 1])->assertStatus(422);
        $this->adminPost('bulk-update', ['nodes' => ['vless:' . $node->id]])->assertStatus(422);
        $this->adminPost('bulk-update', ['nodes' => ['vless:' . $node->id], 'tls' => 2])->assertStatus(422);
        $this->adminPost('bulk-update', ['nodes' => ['vless:' . $node->id], 'rate' => 'abc'])->assertStatus(422);
        $this->adminPost('bulk-update', ['nodes' => ['vless:' . $node->id], 'group_mode' => 'set', 'group_ids' => [999999]])->assertStatus(422);
        $this->adminPost('bulk-update', ['nodes' => ['vless:' . $node->id], 'group_mode' => 'set', 'group_ids' => []])->assertStatus(422);
        $this->postJson($this->url('bulk-update'), ['nodes' => ['vless:' . $node->id], 'rate' => 2], $this->asUser($this->createUser()))->assertStatus(403);
        $this->assertSame('1', $node->fresh()->rate);
    }

    public function testExportExcludesIdAndKeepsEverythingElse()
    {
        $node = $this->makeNode('vless', ['tls' => 2, 'tls_settings' => ['private_key' => 'pk', 'public_key' => 'pub'], 'created_at' => 1700000000]);
        $res = $this->adminPost('export', ['nodes' => ['vless:' . $node->id]])->assertOk();
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $data = json_decode($res->getContent(), true);
        $this->assertSame('v2board-nodes', $data['format']);
        $this->assertCount(1, $data['nodes']);
        $row = $data['nodes'][0];
        $this->assertArrayNotHasKey('id', $row);
        $this->assertSame('vless', $row['type']);
        $this->assertSame((int)$node->id, $row['_ref']);
        $this->assertSame(1700000000, $row['created_at']);
        $this->assertSame('pk', $row['tls_settings']['private_key']);

        $this->makeNode('trojan');
        $all = json_decode($this->adminPost('export', ['all' => 1])->assertOk()->getContent(), true);
        $this->assertSame(2, $all['count']);
        $this->adminPost('export', ['nodes' => []])->assertStatus(500);
    }

    public function testExportImportRoundTripCreatesNewNodesWithParents()
    {
        $parent = $this->makeNode('vless', ['name' => 'P', 'created_at' => 1700000000, 'network_settings' => ['path' => '/ws']]);
        $child = $this->makeNode('vless', ['name' => 'C', 'parent_id' => $parent->id]);
        $ss = $this->makeNode('shadowsocks', ['name' => 'S', 'cipher' => '2022-blake3-aes-128-gcm']);
        $export = $this->adminPost('export', ['nodes' => ['vless:' . $child->id, 'vless:' . $parent->id, 'shadowsocks:' . $ss->id]])->getContent();

        $res = $this->adminPost('import', ['secret_payload' => $export])->assertOk();
        $this->assertSame(3, $res->json('data.created'));
        $this->assertSame([], $res->json('data.warnings'));
        $this->assertSame(4, ServerVless::count());
        $newParent = ServerVless::where('name', 'P')->orderByDesc('id')->first();
        $newChild = ServerVless::where('name', 'C')->orderByDesc('id')->first();
        $this->assertNotEquals($parent->id, $newParent->id);
        $this->assertSame((int)$newParent->id, (int)$newChild->parent_id);
        $this->assertSame(1700000000, $newParent->created_at); // keeps the server key derived from created_at
        $this->assertSame(['path' => '/ws'], $newParent->network_settings);
        $this->assertSame('2022-blake3-aes-128-gcm', ServerShadowsocks::orderByDesc('id')->first()->cipher);
    }

    public function testImportParentNotInFile()
    {
        $parent = $this->makeNode('trojan');
        $payload = ['nodes' => [
            ['type' => 'trojan', 'name' => 'child-local', 'group_id' => [(string)$this->defaultGroupId()], 'host' => 'h', 'port' => '443', 'server_port' => 443, 'rate' => '1', 'parent_id' => $parent->id],
            ['type' => 'trojan', 'name' => 'child-gone', 'group_id' => [(string)$this->defaultGroupId()], 'host' => 'h', 'port' => '443', 'server_port' => 443, 'rate' => '1', 'parent_id' => 99999],
        ]];
        $res = $this->adminPost('import', ['secret_payload' => json_encode($payload)])->assertOk();
        $this->assertCount(1, $res->json('data.warnings'));
        $this->assertSame((int)$parent->id, (int)ServerTrojan::where('name', 'child-local')->first()->parent_id);
        $this->assertNull(ServerTrojan::where('name', 'child-gone')->first()->parent_id);
    }

    public function testImportAcceptsAliasesAndJsonStrings()
    {
        $payload = [[
            'type' => 'v2ray', 'name' => 'vm', 'group_id' => json_encode([(string)$this->defaultGroupId()]),
            'host' => 'h', 'port' => '10000-20000', 'server_port' => 443, 'rate' => 1, 'network' => 'ws',
            'networkSettings' => '{"path":"/x"}', 'tls' => 0, 'show' => true, 'unknown_col' => 'x',
        ]];
        $res = $this->adminPost('import', ['secret_payload' => json_encode($payload)])->assertOk();
        $this->assertSame(1, $res->json('data.created'));
        $this->assertStringContainsString('vmess.unknown_col', $res->json('data.warnings.0'));
        $node = ServerVmess::where('name', 'vm')->first();
        $this->assertSame(['path' => '/x'], $node->networkSettings);
        $this->assertSame(1, (int)$node->show);
    }

    public function testImportValidationIsAllOrNothing()
    {
        $gid = (string)$this->defaultGroupId();
        $good = ['type' => 'trojan', 'name' => 'ok', 'group_id' => [$gid], 'host' => 'h', 'port' => '443', 'server_port' => 443, 'rate' => '1'];
        $cases = [
            [$good, array_merge($good, ['host' => null])],                    // missing required
            [$good, array_merge($good, ['group_id' => ['999999']])],          // unknown group
            [$good, array_merge($good, ['type' => 'wireguard'])],             // unknown type
            [$good, array_merge($good, ['server_port' => 70000])],            // bad port
            [$good, ['type' => 'vless', 'name' => 'v', 'group_id' => [$gid], 'host' => 'h', 'port' => '1', 'server_port' => 1, 'rate' => '1', 'network' => 'tcp', 'tls' => 5]],
            [$good, ['type' => 'hysteria', 'name' => 'h', 'group_id' => [$gid], 'host' => 'h', 'port' => '1', 'server_port' => 1, 'rate' => '1', 'up_mbps' => 1, 'down_mbps' => 1]], // no version
            [$good, array_merge($good, ['route_id' => ['424242']])],          // unknown route
        ];
        foreach ($cases as $i => $nodes) {
            $res = $this->adminPost('import', ['secret_payload' => json_encode(['nodes' => $nodes])]);
            $res->assertStatus(422);
            $this->assertStringContainsString('第 2 个节点', json_encode($res->json('errors.payload'), JSON_UNESCAPED_UNICODE), 'case ' . $i);
        }
        $this->assertSame(0, ServerTrojan::count());

        $this->adminPost('import', ['secret_payload' => 'not json'])->assertStatus(422);
        $this->adminPost('import', ['secret_payload' => json_encode(['format' => 'other', 'nodes' => [$good]])])->assertStatus(422);
        $this->adminPost('import', ['secret_payload' => json_encode(['nodes' => []])])->assertStatus(422);
        $this->adminPost('import', [])->assertStatus(500);
        $this->assertSame(0, ServerTrojan::count());
    }

    public function testImportPayloadIsMaskedInAuditLog()
    {
        $gid = (string)$this->defaultGroupId();
        $payload = json_encode(['nodes' => [['type' => 'trojan', 'name' => 'audit', 'group_id' => [$gid], 'host' => 'h', 'port' => '443', 'server_port' => 443, 'rate' => '1', 'server_name' => 'very-secret-sni']]]);
        $this->adminPost('import', ['secret_payload' => $payload])->assertOk();
        $log = \App\Models\AdminAuditLog::orderByDesc('id')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('very-secret-sni', json_encode($log->params));
    }

    public function testParseRefs()
    {
        $this->assertSame([['vmess', 3], ['vless', 4]], NodeRegistry::parseRefs(['v2ray:3', 'vless:4', 'vless:4', 'nope:1', 'vless:x', ['type' => 'vless', 'id' => 4], 'vless:0']));
    }
}
