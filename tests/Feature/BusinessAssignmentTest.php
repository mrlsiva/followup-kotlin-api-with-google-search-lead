<?php

namespace Tests\Feature;

use App\Models\BusinessLead;
use App\Models\Followup;
use App\Models\User;
use App\Services\BusinessFinder\BusinessLeadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BusinessAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;
    private User $sales;        // in the manager's team
    private User $sales2;       // in the manager's team
    private User $researcher;   // in the manager's team
    private User $outsider;     // another team

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:00:00')); // a Tuesday
        $this->manager = $this->makeUser('manager');
        $this->sales = $this->makeUser('sales', $this->manager->id, 'Priya');
        $this->sales2 = $this->makeUser('sales', $this->manager->id, 'Arun');
        $this->researcher = $this->makeUser('researcher', $this->manager->id, 'Rita');
        $this->outsider = $this->makeUser('sales');
    }

    private function makeUser(string $role, ?int $managerId = null, ?string $name = null): User
    {
        $u = User::factory()->create($name ? ['name' => $name] : []);
        $u->forceFill(['role' => $role, 'manager_id' => $managerId])->save();

        return $u->refresh();
    }

    private function researched(string $name, string $phone): BusinessLead
    {
        return app(BusinessLeadService::class)->create($this->researcher, [
            'business_name' => $name, 'category' => 'Hotels', 'phone' => $phone, 'city' => 'Madurai',
        ], ['save_to_crm' => false]);
    }

    // ---------------- API ----------------

    public function test_assignees_list_is_for_managers_only(): void
    {
        Sanctum::actingAs($this->manager);
        $names = collect($this->getJson('/api/business-finder/assignees')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertEqualsCanonicalizing([$this->manager->name, 'Priya', 'Arun'], $names);   // no researcher, no outsider
        $this->getJson('/api/auth/me')->assertJsonPath('data.can_assign_businesses', true);

        Sanctum::actingAs($this->sales);
        $this->getJson('/api/business-finder/assignees')->assertForbidden();
        $this->getJson('/api/auth/me')->assertJsonPath('data.can_assign_businesses', false);
    }

    public function test_assign_before_saving_then_salesperson_saves_it_to_crm(): void
    {
        $b = $this->researched('Blue Hotel', '9555555555');

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/business-finder/leads/{$b->id}/assign", ['assign_to' => $this->sales->id])
            ->assertOk()->assertJsonPath('result', 'assigned')
            ->assertJsonPath('data.assigned_to.name', 'Priya')
            ->assertJsonPath('data.found_by.name', 'Rita')
            ->assertJsonPath('data.saved_to_crm', false);

        // The salesperson sees it in the app (default list = found by or assigned to me) and can work on it
        Sanctum::actingAs($this->sales);
        $this->getJson('/api/business-finder/leads')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/business-finder/leads?assigned_to=me')->assertJsonCount(1, 'data');
        $this->getJson("/api/business-finder/leads/{$b->id}")->assertOk();
        $this->postJson("/api/business-finder/leads/{$b->id}/verify-contact", ['verification_status' => 'Verified'])->assertOk();
        $this->deleteJson("/api/business-finder/leads/{$b->id}")->assertForbidden();   // only the finder / manager removes it

        $this->postJson("/api/business-finder/leads/{$b->id}/convert", ['next_followup_date' => '2026-11-11', 'next_followup_time' => '11:00'])
            ->assertOk()->assertJsonPath('lead.name', 'Blue Hotel');
        $b->refresh();
        $this->assertSame($this->sales->id, $b->lead->user_id);        // the lead is the salesperson's
        $this->assertSame($this->researcher->id, $b->user_id);         // the researcher keeps the credit
        $this->assertSame($this->sales->id, $b->assigned_to);
        $this->assertSame($this->sales->id, $b->lead->followups()->pending()->first()->user_id);

        // Others outside the assignment cannot see it
        Sanctum::actingAs($this->sales2);
        $this->getJson("/api/business-finder/leads/{$b->id}")->assertNotFound();
        $this->getJson('/api/business-finder/leads')->assertJsonCount(0, 'data');

        // The researcher still sees their business
        Sanctum::actingAs($this->researcher);
        $this->getJson("/api/business-finder/leads/{$b->id}")->assertOk()->assertJsonPath('data.assigned_to.id', $this->sales->id);
    }

    public function test_assign_and_save_to_crm_at_once_then_move_the_lead_later(): void
    {
        $b = $this->researched('Green Lodge', '9444444444');
        Sanctum::actingAs($this->manager);

        $this->postJson("/api/business-finder/leads/{$b->id}/assign", [
            'assign_to' => $this->sales->id, 'save_to_crm' => true, 'priority' => 'High',
            'next_followup_date' => '2026-11-12', 'next_followup_time' => '10:30',
        ])->assertOk()->assertJsonPath('result', 'saved_to_crm')
            ->assertJsonPath('lead.priority', 'High')
            ->assertJsonPath('data.lead.owner.name', 'Priya');
        $lead = $b->refresh()->lead;
        $this->assertSame($this->sales->id, $lead->user_id);
        $this->assertSame('2026-11-12 10:30', $lead->next_followup_at->format('Y-m-d H:i'));

        // Reassign later: the lead and all its follow-ups move; the researcher keeps the credit
        $this->postJson("/api/business-finder/leads/{$b->id}/assign", ['assign_to' => $this->sales2->id])
            ->assertOk()->assertJsonPath('result', 'lead_moved')->assertJsonPath('data.assigned_to.name', 'Arun');
        $this->assertSame($this->sales2->id, $lead->refresh()->user_id);
        $this->assertSame(0, Followup::where('lead_id', $lead->id)->where('user_id', '!=', $this->sales2->id)->count());
        $this->assertSame($this->researcher->id, $b->refresh()->user_id);

        // Same person again: nothing changes. A saved business cannot be "unassigned".
        $this->postJson("/api/business-finder/leads/{$b->id}/assign", ['assign_to' => $this->sales2->id])->assertJsonPath('result', 'unchanged');
        $this->postJson("/api/business-finder/leads/{$b->id}/assign", ['assign_to' => null])->assertStatus(422);
    }

    public function test_assignment_permissions_and_validation(): void
    {
        $b = $this->researched('Red Inn', '9333333333');

        Sanctum::actingAs($this->sales);   // sales cannot assign (and cannot even see it yet)
        $this->postJson('/api/business-finder/leads/bulk-assign', ['ids' => [$b->id], 'assign_to' => $this->sales->id])->assertForbidden();

        Sanctum::actingAs($this->researcher);   // the finder cannot assign either
        $this->postJson("/api/business-finder/leads/{$b->id}/assign", ['assign_to' => $this->sales->id])->assertForbidden();

        Sanctum::actingAs($this->manager);
        $url = "/api/business-finder/leads/{$b->id}/assign";
        $this->postJson($url, ['assign_to' => $this->outsider->id])->assertForbidden();     // outside the team
        $this->postJson($url, ['assign_to' => $this->researcher->id])->assertForbidden();   // researchers do no CRM work
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['assign_to']);
        $this->postJson($url, ['assign_to' => null, 'save_to_crm' => true])->assertUnprocessable()->assertJsonValidationErrors(['assign_to']);

        // Take the assignment back
        $this->postJson($url, ['assign_to' => $this->sales->id])->assertJsonPath('result', 'assigned');
        $this->postJson($url, ['assign_to' => null])->assertOk()->assertJsonPath('result', 'unassigned')->assertJsonPath('data.assigned_to', null);

        // Another team's manager cannot touch it
        Sanctum::actingAs($this->makeUser('manager'));
        $this->postJson($url, ['assign_to' => null])->assertNotFound();
    }

    public function test_manager_lists_team_businesses_in_the_app(): void
    {
        $this->researched('Blue Hotel', '9555555555');
        $this->researched('Green Lodge', '9444444444');
        Sanctum::actingAs($this->manager);

        $this->getJson('/api/business-finder/leads')->assertJsonCount(0, 'data');   // default: mine
        $this->getJson('/api/business-finder/leads?owner=team')->assertJsonCount(2, 'data')->assertJsonPath('data.0.found_by.name', 'Rita');
        $this->getJson("/api/business-finder/leads?owner={$this->researcher->id}&assigned_to=none&saved=0")->assertJsonCount(2, 'data');
    }

    public function test_bulk_assign_reports_each_business(): void
    {
        $plain = $this->researched('Blue Hotel', '9555555555');
        $saved = $this->researched('Green Lodge', '9444444444');
        $dup = $this->researched('Red Inn', '9333333333');
        $foreign = app(BusinessLeadService::class)->create($this->outsider, ['business_name' => 'Elsewhere', 'category' => 'Hotels', 'phone' => '9222222222'], ['save_to_crm' => false]);
        Sanctum::actingAs($this->sales);
        $this->postJson('/api/leads', ['name' => 'Existing', 'mobile' => '9333333333', 'source' => 'Call', 'priority' => 'Low'])->assertCreated();

        Sanctum::actingAs($this->manager);
        $this->postJson("/api/business-finder/leads/{$saved->id}/assign", ['assign_to' => $this->sales2->id, 'save_to_crm' => true])->assertOk();

        $res = $this->postJson('/api/business-finder/leads/bulk-assign', [
            'ids' => [$plain->id, $saved->id, $dup->id, $foreign->id], 'assign_to' => $this->sales->id,
            'save_to_crm' => true, 'next_followup_date' => '2026-11-11',
        ])->assertOk();

        $res->assertJsonPath('summary.saved_to_crm', 1)->assertJsonPath('summary.lead_moved', 1)->assertJsonPath('summary.failed', 2);
        $byId = collect($res->json('results'))->keyBy('id');
        $this->assertSame('saved_to_crm', $byId[$plain->id]['result']);
        $this->assertSame('lead_moved', $byId[$saved->id]['result']);
        $this->assertStringContainsString('Priya', $byId[$dup->id]['message']);   // the salesperson already has this phone
        $this->assertSame('Not found.', $byId[$foreign->id]['message']);

        $this->assertSame($this->sales->id, $plain->refresh()->lead->user_id);
        $this->assertSame('2026-11-11', $plain->lead->next_followup_at->format('Y-m-d'));
        $this->assertSame($this->sales->id, $saved->refresh()->lead->user_id);
        $this->assertNull($dup->refresh()->lead_id);             // failed one is left as it was
        $this->assertNull($foreign->refresh()->assigned_to);

        // Plain assignment in bulk (no CRM)
        $other = $this->researched('Yellow Mess', '9111111111');
        $this->postJson('/api/business-finder/leads/bulk-assign', ['ids' => [$other->id], 'assign_to' => $this->sales2->id])
            ->assertOk()->assertJsonPath('summary.assigned', 1);
        $this->assertSame($this->sales2->id, $other->refresh()->assigned_to);
        $this->assertNull($other->lead_id);
    }

    // ---------------- Web panel ----------------

    public function test_web_manager_assigns_and_bulk_assigns(): void
    {
        $b = $this->researched('Blue Hotel', '9555555555');
        $c = $this->researched('Green Lodge', '9444444444');
        $this->actingAs($this->manager);

        $this->get(route('businesses.show', $b))->assertOk()->assertSee(route('businesses.assign', $b))->assertSee('Assign to a salesperson');
        $this->get(route('businesses.index'))->assertOk()->assertSee(route('businesses.bulk-assign'));

        $this->post(route('businesses.assign', $b), ['assign_to' => $this->sales->id])->assertRedirect()->assertSessionHas('success');
        $this->assertSame($this->sales->id, $b->refresh()->assigned_to);
        $this->get(route('businesses.index', ['assigned_to' => $this->sales->id]))->assertSee('Blue Hotel')->assertDontSee('Green Lodge');

        $this->post(route('businesses.bulk-assign'), ['ids' => [$b->id, $c->id], 'assign_to' => $this->sales2->id, 'save_to_crm' => '1'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame($this->sales2->id, $b->refresh()->lead->user_id);
        $this->assertSame($this->sales2->id, $c->refresh()->lead->user_id);

        // Saved now: the page offers to move the lead
        $this->get(route('businesses.show', $b))->assertSee('Move lead to another salesperson');
        $this->post(route('businesses.assign', $b), ['assign_to' => $this->outsider->id])->assertForbidden();
    }

    public function test_web_salesperson_sees_and_saves_assigned_business(): void
    {
        $b = $this->researched('Blue Hotel', '9555555555');
        $b->forceFill(['assigned_to' => $this->sales->id, 'assigned_at' => now()])->save();
        $this->actingAs($this->sales);

        $this->get(route('businesses.index'))->assertSee('Blue Hotel');
        $this->get(route('businesses.show', $b))->assertOk()->assertSee('Assigned to you')
            ->assertSee(route('businesses.convert', $b))->assertDontSee(route('businesses.assign', $b))
            ->assertDontSee('Remove this business?');
        $this->delete(route('businesses.destroy', $b))->assertForbidden();
        $this->post(route('businesses.assign', $b), ['assign_to' => $this->sales->id])->assertForbidden();

        $this->post(route('businesses.convert', $b))->assertRedirect()->assertSessionHas('success');
        $this->assertSame($this->sales->id, $b->refresh()->lead->user_id);

        $this->actingAs($this->sales2)->get(route('businesses.show', $b))->assertNotFound();
    }
}
