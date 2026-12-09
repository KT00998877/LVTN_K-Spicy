<?php

namespace Tests\Feature;

use App\Models\{ContactMessage, Role, User};
use App\Notifications\ContactReplyNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContactReplyTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_tracks_reply_and_only_manager_can_access_inbox(): void
    {
        config(['mail.default' => 'log']);
        Notification::fake();
        $draft = [
            'name' => 'Khách thử', 'email' => 'contact@example.test', 'topic' => 'FEEDBACK',
            'message' => 'Nhà hàng có chỗ cho xe lăn không?',
        ];
        $path = $this->postJson('/api/contact', $draft)->assertCreated()->json('data.tracking_path');
        $id = ContactMessage::sole()->id;
        $key = explode('#k-', $path, 2)[1];
        $public = '/api/contact/'.$id;
        $inbox = '/api/staff/manager/contacts';

        $this->getJson($public)->assertNotFound();
        $this->getJson($public, ['X-Contact-Key' => str_repeat('0', 64)])->assertNotFound();
        $this->getJson($public, ['X-Contact-Key' => $key])->assertOk()->assertJsonPath('data.reply', null);
        $this->getJson($inbox)->assertUnauthorized();

        Sanctum::actingAs($this->userWithRole('CUSTOMER'));
        $this->getJson($inbox.'/'.$id)->assertForbidden();
        $this->postJson($inbox.'/'.$id.'/reply', ['reply' => 'Không được phép'])->assertForbidden();

        $manager = $this->userWithRole('MANAGER');
        Sanctum::actingAs($manager);
        $this->getJson($inbox.'?status=pending')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.email');
        $this->getJson($inbox.'/'.$id)->assertOk()->assertJsonPath('data.message', $draft['message'])
            ->assertJsonMissingPath('data.tracking_path');
        $reply = ['reply' => 'Nhà hàng có lối vào dành cho xe lăn.'];
        $this->postJson($inbox.'/'.$id.'/reply', $reply)->assertOk()->assertJsonPath('data.reply', $reply['reply'])
            ->assertJsonPath('data.reply_emailed_at', null);
        $this->postJson($inbox.'/'.$id.'/reply', $reply)->assertOk();
        $this->postJson($inbox.'/'.$id.'/reply', ['reply' => 'Ghi đè'])->assertConflict();
        $this->assertDatabaseHas('contact_messages', ['id' => $id, 'replied_by' => $manager->id, 'reply' => $reply['reply']]);
        $this->getJson($inbox.'?status=pending')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($inbox.'?status=replied')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($public, ['X-Contact-Key' => $key])->assertOk()
            ->assertJsonPath('data.reply', $reply['reply'])->assertJsonMissingPath('data.email')->assertJsonMissingPath('data.message');
        Notification::assertNothingSent();
    }

    public function test_existing_contact_can_be_replied_to_and_email_notification_runs_once(): void
    {
        config(['mail.default' => 'smtp']);
        Notification::fake();
        $contact = ContactMessage::create([
            'name' => 'Khách cũ', 'email' => 'existing@example.test', 'topic' => 'OTHER', 'message' => 'Xin chào',
        ]);
        Sanctum::actingAs($this->userWithRole('MANAGER'));
        $path = '/api/staff/manager/contacts/'.$contact->id.'/reply';
        $this->postJson($path, ['reply' => 'Cảm ơn bạn đã liên hệ.'])->assertOk();
        $this->postJson($path, ['reply' => 'Cảm ơn bạn đã liên hệ.'])->assertOk();

        Notification::assertSentOnDemand(ContactReplyNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $contact->email);
        Notification::assertCount(1);
        $this->assertNotNull($contact->fresh()->reply_emailed_at);
    }

    public function test_customer_can_read_own_contact_and_receives_one_notification(): void
    {
        Notification::fake();
        $path = '/api/contact/me';
        $draft = [
            'name' => 'Khách thử', 'email' => 'contact@example.test',
            'topic' => 'FEEDBACK', 'message' => 'Tôi muốn góp ý về dịch vụ.',
        ];
        $this->getJson($path)->assertUnauthorized();
        $this->postJson($path, $draft)->assertUnauthorized();
        $guest = ContactMessage::create($draft);

        $customer = $this->userWithRole('CUSTOMER');
        $other = $this->userWithRole('CUSTOMER');
        Sanctum::actingAs($customer);
        $id = $this->postJson($path, [...$draft, 'customer_id' => $other->id])
            ->assertCreated()->assertJsonMissingPath('data.tracking_path')->json('data.id');
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson($path.'/'.$guest->id)->assertNotFound();
        $this->getJson('/api/contact/'.$id, ['X-Contact-Key' => ContactMessage::findOrFail($id)->trackingKey()])
            ->assertNotFound();

        Sanctum::actingAs($other);
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path.'/'.$id)->assertNotFound();

        Sanctum::actingAs($this->userWithRole('MANAGER'));
        $replyPath = '/api/staff/manager/contacts/'.$id.'/reply';
        $reply = ['reply' => 'Cảm ơn bạn đã góp ý.'];
        $this->postJson($replyPath, $reply)->assertOk()->assertJsonPath('data.has_customer_account', true)
            ->assertJsonMissingPath('data.tracking_path');
        $this->postJson($replyPath, $reply)->assertOk();

        Sanctum::actingAs($customer);
        $this->getJson($path.'/'.$id)->assertOk()->assertJsonPath('data.reply', $reply['reply'])
            ->assertJsonMissingPath('data.email');
        $this->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.data.event', 'CONTACT_REPLIED')
            ->assertJsonPath('data.data.0.data.url', '/lien-he?tin='.$id)->assertJsonPath('unread_count', 1);

        Sanctum::actingAs($other);
        $this->getJson('/api/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
        Notification::assertNothingSent();
    }

    private function userWithRole(string $code): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $role = Role::firstOrCreate(['code' => $code], ['name' => $code]);
        $user->roles()->attach($role->id, ['assigned_at' => now()]);

        return $user;
    }
}
