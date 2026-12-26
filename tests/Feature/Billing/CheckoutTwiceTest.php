<?php

declare(strict_types = 1);

namespace Tests\Feature\Billing;

use Tests\TestCase;
use App\Models\PlanPrice;
use App\Models\Subscription;
use App\Enums\SubscriptionStatus;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CreatesLedgerFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * A double click on Subscribe must never open two checkouts.
 *
 * Two open gateway subscriptions are two mandates a customer could authorise
 * — the road to being charged twice. The second request gets the FIRST
 * checkout back, and only one subscription is ever created at Razorpay.
 */
final class CheckoutTwiceTest extends TestCase
{
    use CreatesLedgerFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->seedPlans();
        $this->setUpPassport();

        config(['razorpay.key' => 'rzp_test_key', 'razorpay.secret' => 'test_secret']);

        // The seeder leaves these empty until synced with Razorpay.
        PlanPrice::query()->update(['gateway_plan_id' => 'plan_test']);

        Http::fake([
            'api.razorpay.com/v1/customers' => Http::response(['id' => 'cust_test']),
            'api.razorpay.com/v1/subscriptions' => Http::sequence()
                ->push(['id' => 'sub_first', 'short_url' => 'https://rzp.io/i/first', 'status' => 'created'])
                ->push(['id' => 'sub_second', 'short_url' => 'https://rzp.io/i/second', 'status' => 'created']),
            '*' => Http::response([]),
        ]);
    }

    #[Test]
    public function subscribing_twice_returns_the_same_checkout(): void
    {
        $this->actingAsUser($this->makeUser());

        $first = $this->postJson('/api/v1/billing/checkout', ['plan_code' => 'basic_monthly'])
            ->assertCreated()
            ->json('data');

        $second = $this->postJson('/api/v1/billing/checkout', ['plan_code' => 'basic_monthly'])
            ->assertCreated()
            ->json('data');

        $this->assertSame('sub_first', $first['razorpay_subscription_id']);
        $this->assertSame('sub_first', $second['razorpay_subscription_id']);
        $this->assertSame($first['hosted_url'], $second['hosted_url']);

        // Exactly one subscription created at Razorpay, however many clicks.
        $created = Http::recorded(static fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/subscriptions'));
        $this->assertCount(1, $created);

        $this->assertSame(1, Subscription::query()->where('status', SubscriptionStatus::Pending)->count());
    }

    #[Test]
    public function a_billing_action_already_running_is_refused_not_repeated(): void
    {
        $user = $this->makeUser();
        $this->actingAsUser($user);

        // What a request still in flight looks like to a second one.
        $lock = Cache::lock('billing:user:' . $user->id, 60);
        $this->assertTrue($lock->get());

        $this->postJson('/api/v1/billing/checkout', ['plan_code' => 'basic_monthly'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'DUPLICATE_REQUEST');

        $lock->release();

        Http::assertNothingSent();
        $this->assertSame(0, Subscription::query()->where('status', SubscriptionStatus::Pending)->count());
    }
}
