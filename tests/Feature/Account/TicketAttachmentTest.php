<?php

namespace Tests\Feature\Account;

use App\Ext\TicketAttachment\TicketAttachmentService;
use App\Models\Ticket;
use App\Models\TicketAttachment;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\TicketService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\DatabaseTestCase;

class TicketAttachmentTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        config([
            'v2board.rate_limit_enable' => 0,
            'v2board.ticket_attachment_enable' => 1,
            'v2board.ticket_attachment_max_kb' => 512,
            'v2board.ticket_attachment_max_count' => 2,
        ]);
    }

    /*
     * Tickets and user replies are created through the models / TicketService rather than the
     * user ticket endpoints: those call ip-api.com for the Telegram notice (no network in tests).
     * The binding listener hooks TicketMessage::created, which both paths go through.
     */
    private function openTicket(User $user): Ticket
    {
        $ticket = Ticket::create(['user_id' => $user->id, 'subject' => 'Help', 'level' => 1]);
        TicketMessage::create(['user_id' => $user->id, 'ticket_id' => $ticket->id, 'message' => 'first']);
        return $ticket;
    }

    private function userReply(User $user, Ticket $ticket, string $message): void
    {
        $this->assertNotFalse((new TicketService())->reply($ticket->fresh(), $message, $user->id));
    }

    private function upload(array $headers, int $ticketId, UploadedFile $file, bool $admin = false)
    {
        $url = $admin ? '/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/upload' : '/api/v1/user/ext/ticket-attachment/upload';
        return $this->post($url, ['ticket_id' => $ticketId, 'file' => $file], $headers + ['Accept' => 'application/json']);
    }

    public function testDisabledByDefault()
    {
        config(['v2board.ticket_attachment_enable' => null]);
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $this->upload($this->asUser($user), $ticket->id, UploadedFile::fake()->image('a.png'))->assertStatus(403);
    }

    public function testUploadAttachesToOwnLatestMessageAndIsServedToOwnerAndAdmin()
    {
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $headers = $this->asUser($user);
        $data = $this->upload($headers, $ticket->id, UploadedFile::fake()->image('photo.png', 40, 30))->assertOk()->json('data');
        $first = TicketMessage::where('ticket_id', $ticket->id)->first();
        $this->assertSame($first->id, $data['message_id']);
        $this->assertSame('image/png', $data['mime']);
        $this->assertSame(40, $data['width']);
        $this->assertArrayNotHasKey('file_name', $data);

        $a = TicketAttachment::find($data['id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $a->file_name);
        Storage::disk('local')->assertExists('ext-tickets/' . $a->file_name);

        $file = $this->get('/api/v1/user/ext/ticket-attachment/file?id=' . $a->id, $headers);
        $file->assertOk();
        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $file->headers->get('Content-Security-Policy'));
        $this->assertSame(Storage::disk('local')->get('ext-tickets/' . $a->file_name), $file->getContent());

        $list = $this->getJson('/api/v1/user/ext/ticket-attachment/fetch?ticket_id=' . $ticket->id, $headers)->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertTrue($list[0]['mine']);

        // another user can neither list nor download
        $stranger = $this->asUser($this->createUser());
        $this->getJson('/api/v1/user/ext/ticket-attachment/fetch?ticket_id=' . $ticket->id, $stranger)->assertStatus(404);
        $this->getJson('/api/v1/user/ext/ticket-attachment/file?id=' . $a->id, $stranger)->assertStatus(404);
        // unauthenticated
        $this->getJson('/api/v1/user/ext/ticket-attachment/file?id=' . $a->id)->assertStatus(403);

        // admin can
        $admin = $this->asUser($this->createAdmin());
        $this->get('/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/file?id=' . $a->id, $admin)->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/fetch?ticket_id=' . $ticket->id, $admin)->json('data'));
    }

    public function testStagedUploadIsBoundToNextReply()
    {
        $user = $this->createUser();
        $adminUser = $this->createAdmin();
        $admin = $this->asUser($adminUser);
        $ticket = $this->openTicket($user);
        $this->postJson('/api/v1/' . $this->adminPath() . '/ticket/reply', ['id' => $ticket->id, 'message' => 'send a screenshot'], $admin)->assertOk();

        $headers = $this->asUser($user);
        $data = $this->upload($headers, $ticket->id, UploadedFile::fake()->image('s.jpg', 20, 20))->assertOk()->json('data');
        $this->assertNull($data['message_id']);
        $this->assertSame('image/jpeg', $data['mime']);
        // staged uploads are private to the uploader
        $this->assertCount(0, $this->getJson('/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/fetch?ticket_id=' . $ticket->id, $admin)->json('data'));
        $this->getJson('/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/file?id=' . $data['id'], $admin)->assertStatus(404);

        $this->userReply($user, $ticket, 'here it is');
        $reply = TicketMessage::where('ticket_id', $ticket->id)->orderBy('id', 'DESC')->first();
        $this->assertSame('here it is', $reply->message);
        $this->assertSame($reply->id, TicketAttachment::find($data['id'])->message_id);
        $this->assertCount(1, $this->getJson('/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/fetch?ticket_id=' . $ticket->id, $admin)->json('data'));

        // admin staged upload is bound to the admin's next reply
        $adminUpload = $this->upload($admin, $ticket->id, UploadedFile::fake()->image('a.gif', 5, 5), true)->assertOk()->json('data');
        $this->assertNull($adminUpload['message_id']);
        $this->postJson('/api/v1/' . $this->adminPath() . '/ticket/reply', ['id' => $ticket->id, 'message' => 'thanks'], $admin)->assertOk();
        $adminMsg = TicketMessage::where('ticket_id', $ticket->id)->where('user_id', $adminUser->id)->orderBy('id', 'DESC')->first();
        $this->assertSame($adminMsg->id, TicketAttachment::find($adminUpload['id'])->message_id);
        $this->assertCount(2, $this->getJson('/api/v1/user/ext/ticket-attachment/fetch?ticket_id=' . $ticket->id, $headers)->json('data'));
    }

    public function testRejectsNonImagesOversizeAndTooMany()
    {
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $headers = $this->asUser($user);

        $this->upload($headers, $ticket->id, UploadedFile::fake()->createWithContent('evil.png', '<?php echo 1; ?>'))->assertStatus(422);
        $this->upload($headers, $ticket->id, UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->assertStatus(422);
        $this->upload($headers, $ticket->id, UploadedFile::fake()->image('b.bmp', 5, 5))->assertStatus(422);
        $this->upload($headers, $ticket->id, UploadedFile::fake()->create('big.png', 600, 'image/png'))->assertStatus(422);
        $this->assertSame(0, TicketAttachment::count());

        $this->upload($headers, $ticket->id, UploadedFile::fake()->image('1.webp', 5, 5))->assertOk()->assertJsonPath('data.mime', 'image/webp');
        $this->upload($headers, $ticket->id, UploadedFile::fake()->image('2.png', 5, 5))->assertOk();
        $this->upload($headers, $ticket->id, UploadedFile::fake()->image('3.png', 5, 5))->assertStatus(422);
        $this->assertSame(2, TicketAttachment::count());
        $this->assertCount(2, Storage::disk('local')->files('ext-tickets'));
    }

    public function testClosedTicketAndForeignTicket()
    {
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $headers = $this->asUser($user);
        $other = $this->createUser();
        $this->upload($this->asUser($other), $ticket->id, UploadedFile::fake()->image('a.png'))->assertStatus(404);
        Ticket::where('id', $ticket->id)->update(['status' => 1]);
        $this->upload($headers, $ticket->id, UploadedFile::fake()->image('a.png'))->assertStatus(422);
    }

    public function testDeleteOwnAttachmentOnly()
    {
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $headers = $this->asUser($user);
        $admin = $this->asUser($this->createAdmin());
        $this->postJson('/api/v1/' . $this->adminPath() . '/ticket/reply', ['id' => $ticket->id, 'message' => 'reply'], $admin)->assertOk();
        $adminUpload = $this->upload($admin, $ticket->id, UploadedFile::fake()->image('a.png'), true)->assertOk()->json('data');
        $this->assertNotNull($adminUpload['message_id']); // admin wrote the latest message
        $own = $this->upload($headers, $ticket->id, UploadedFile::fake()->image('b.png'))->assertOk()->json('data');

        $this->postJson('/api/v1/user/ext/ticket-attachment/delete', ['id' => $adminUpload['id']], $headers)->assertStatus(403);
        $this->postJson('/api/v1/user/ext/ticket-attachment/delete', ['id' => $own['id']], $headers)->assertOk();
        $this->assertNull(TicketAttachment::find($own['id']));
        $this->assertCount(1, Storage::disk('local')->files('ext-tickets'));
        $this->postJson('/api/v1/' . $this->adminPath() . '/ext/ticket-attachment/delete', ['id' => $adminUpload['id']], $admin)->assertOk();
        $this->assertCount(0, Storage::disk('local')->files('ext-tickets'));
    }

    public function testCleanupRemovesExpiredStagedAndOrphans()
    {
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $admin = $this->asUser($this->createAdmin());
        $this->postJson('/api/v1/' . $this->adminPath() . '/ticket/reply', ['id' => $ticket->id, 'message' => 'reply'], $admin)->assertOk();
        $headers = $this->asUser($user);
        $staged = $this->upload($headers, $ticket->id, UploadedFile::fake()->image('a.png'))->assertOk()->json('data');
        $fresh = $this->upload($headers, $ticket->id, UploadedFile::fake()->image('b.png'))->assertOk()->json('data');
        TicketAttachment::where('id', $staged['id'])->update(['created_at' => time() - TicketAttachmentService::STAGED_TTL - 5]);

        $other = $this->openTicket($this->createUser());
        $orphan = TicketAttachment::create(['ticket_id' => $other->id, 'message_id' => 1, 'uploader_id' => 1, 'file_name' => str_repeat('a', 32) . '.png', 'mime' => 'image/png', 'size' => 1]);
        Storage::disk('local')->put('ext-tickets/' . $orphan->file_name, 'x');
        Ticket::where('id', $other->id)->delete();

        $this->artisan('ticket-attachment:cleanup')->assertExitCode(0);
        $this->assertNull(TicketAttachment::find($staged['id']));
        $this->assertNull(TicketAttachment::find($orphan->id));
        $this->assertNotNull(TicketAttachment::find($fresh['id']));
        $this->assertCount(1, Storage::disk('local')->files('ext-tickets'));

        // an expired staged upload is not bound to a later reply
        $this->userReply($user, $ticket, 'ok');
        $this->assertNotNull(TicketAttachment::find($fresh['id'])->message_id);
    }

    public function testAccountDeletionRemovesAttachments()
    {
        config(['v2board.account_self_delete_enable' => 1, 'v2board.account_delete_grace_days' => 0]);
        $user = $this->createUser();
        $ticket = $this->openTicket($user);
        $headers = $this->asUser($user);
        $this->upload($headers, $ticket->id, UploadedFile::fake()->image('a.png'))->assertOk();
        $this->postJson('/api/v1/user/ext/account/delete', ['password' => 'password123', 'confirm' => 'DELETE'], $headers)->assertOk();
        $this->assertSame(0, TicketAttachment::where('ticket_id', $ticket->id)->count());
        $this->assertCount(0, Storage::disk('local')->files('ext-tickets'));
    }

    public function testPublicConfigExposesLimits()
    {
        $cfg = \App\Utils\ExtConfig::publicConfig('user');
        $this->assertSame(['enabled' => true, 'max_kb' => 512, 'max_count' => 2], $cfg['ticketAttachment']);
        $this->assertArrayHasKey('account', $cfg);
        $this->assertArrayNotHasKey('account', \App\Utils\ExtConfig::publicConfig('admin'));
    }
}
