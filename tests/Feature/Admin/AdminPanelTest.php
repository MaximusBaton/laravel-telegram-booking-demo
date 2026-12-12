<?php

namespace Tests\Feature\Admin;

use App\Models\Booking;
use App\Models\Client;
use App\Models\Service;
use App\Models\Specialist;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = [
        '/admin',
        '/admin/bookings',
        '/admin/bookings/create',
        '/admin/services',
        '/admin/services/create',
        '/admin/specialists',
        '/admin/specialists/create',
        '/admin/time-offs',
        '/admin/time-offs/create',
        '/admin/clients',
        '/admin/clients/create',
        '/admin/event-log',
        '/admin/settings',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-11 08:00', 'Europe/Berlin'));
        $this->seed(DemoSeeder::class);
        $this->admin = User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole();
    }

    public function test_guests_are_sent_to_the_login_page(): void
    {
        foreach (self::PAGES as $page) {
            $this->get($page)->assertRedirect('/admin/login');
        }
    }

    public function test_users_not_marked_as_admins_are_refused(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        foreach (self::PAGES as $page) {
            $this->get($page)->assertForbidden();
        }
    }

    public function test_admins_open_every_page(): void
    {
        $this->actingAs($this->admin);

        $records = [
            '/admin/bookings/'.Booking::query()->value('id'),
            '/admin/services/'.Service::query()->value('id').'/edit',
            '/admin/specialists/'.Specialist::query()->value('id').'/edit',
            '/admin/clients/'.Client::query()->value('id').'/edit',
        ];

        foreach ([...self::PAGES, ...$records] as $page) {
            $this->get($page)->assertOk();
        }
    }

    public function test_the_simulator_is_in_the_menu_with_the_fake_driver(): void
    {
        $this->actingAs($this->admin)
            ->get('/admin')
            ->assertSee(route('simulator.show'), false);
    }
}
