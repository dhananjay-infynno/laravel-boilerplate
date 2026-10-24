<?php

declare(strict_types=1);

namespace Tests\Feature\Attachment;

use App\Models\Entry;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\EntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesLedgerFixtures;
use Tests\TestCase;

/**
 * Receipt attachments: plan-gated adds, owner-only access, the file on the
 * private disk, and `attachment_count` kept in step.
 */
final class EntryAttachmentTest extends TestCase
{
    use CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        $this->setUpPassport();
        Storage::fake('local');
    }

    /** Give the user's current subscription a plan with (or without) attachments. */
    private function allowAttachments(int $userId, bool $allowed): void
    {
        $subscription = Subscription::query()->where('user_id', $userId)->latest('id')->firstOrFail();
        $plan = Plan::query()->findOrFail($subscription->plan_id);
        $plan->update(['features' => array_merge((array) $plan->features, ['attachments' => $allowed])]);
        app(EntitlementService::class)->forget($userId);
    }

    private function entryFor(): array
    {
        [$user, $account] = $this->makeUserWithAccount('1000');
        $entry = $this->credit($user, $account, '100')['entry'];
        $this->actingAsUser($user);

        return [$user, $entry];
    }

    #[Test]
    public function a_receipt_is_stored_privately_and_counted(): void
    {
        [$user, $entry] = $this->entryFor();
        $this->allowAttachments((int) $user->id, true);

        $response = $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->image('bill.jpg', 600, 800),
        ])->assertCreated();

        $this->assertTrue($response->json('data.is_image'));
        $this->assertStringContainsString('signature=', (string) $response->json('data.url'));
        $this->assertSame(1, (int) Entry::query()->whereKey($entry->id)->value('attachment_count'));
        $this->assertCount(1, Storage::disk('local')->allFiles("attachments/{$user->uuid}"));

        $this->getJson("/api/v1/entries/{$entry->uuid}/attachments")->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function a_plan_without_attachments_gets_the_paywall(): void
    {
        [$user, $entry] = $this->entryFor();
        $this->allowAttachments((int) $user->id, false);

        $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->image('bill.jpg'),
        ])->assertStatus(402)->assertJsonPath('error_code', 'FEATURE_NOT_IN_PLAN');

        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    #[Test]
    public function only_images_and_pdfs_under_the_size_limit_are_accepted(): void
    {
        [$user, $entry] = $this->entryFor();
        $this->allowAttachments((int) $user->id, true);

        $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->create('script.exe', 10, 'application/octet-stream'),
        ])->assertStatus(422);

        $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf'),
        ])->assertStatus(422);
    }

    #[Test]
    public function deleting_removes_the_file_and_the_count(): void
    {
        [$user, $entry] = $this->entryFor();
        $this->allowAttachments((int) $user->id, true);

        $uuid = $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->create('bill.pdf', 50, 'application/pdf'),
        ])->assertCreated()->json('data.uuid');

        $this->deleteJson("/api/v1/entries/{$entry->uuid}/attachments/{$uuid}")->assertOk();

        $this->assertSame(0, (int) Entry::query()->whereKey($entry->id)->value('attachment_count'));
        $this->assertCount(0, Storage::disk('local')->allFiles("attachments/{$user->uuid}"));
    }

    #[Test]
    public function another_user_cannot_see_add_or_remove_receipts(): void
    {
        [$owner, $entry] = $this->entryFor();
        $this->allowAttachments((int) $owner->id, true);

        $uuid = $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->image('bill.png'),
        ])->assertCreated()->json('data.uuid');

        $stranger = $this->makeUser();
        $this->actingAsUser($stranger);
        $this->allowAttachments((int) $stranger->id, true);

        $this->getJson("/api/v1/entries/{$entry->uuid}/attachments")->assertNotFound();
        $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", ['file' => UploadedFile::fake()->image('x.png')])->assertNotFound();
        $this->deleteJson("/api/v1/entries/{$entry->uuid}/attachments/{$uuid}")->assertNotFound();
    }

    #[Test]
    public function the_file_link_only_works_signed(): void
    {
        [$user, $entry] = $this->entryFor();
        $this->allowAttachments((int) $user->id, true);

        $data = $this->postJson("/api/v1/entries/{$entry->uuid}/attachments", [
            'file' => UploadedFile::fake()->image('bill.jpg'),
        ])->assertCreated()->json('data');

        $this->get($data['url'])->assertOk();
        $this->get("/api/v1/attachments/{$data['uuid']}/file")->assertForbidden();
    }
}
