<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsCampanasScenario;
use Tests\TestCase;

// The WhatsApp menu entry (features.whatsapp): an admin holding send.whatsapp whose own grupo político has WhatsApp enabled,
// the same checks as the /admin/whatsapp routes.
class WhatsAppMenuTest extends TestCase
{
    use BuildsCampanasScenario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCampanas();
    }

    private function feature($user): bool
    {
        $value = null;
        $this->actingAs($user)->get('/votantes')->assertOk()->assertInertia(function (AssertableInertia $p) use (&$value) {
            $value = $p->toArray()['props']['features']['whatsapp'];
        });

        return $value;
    }

    public function test_an_admin_with_the_permission_sees_the_menu_and_opens_the_page(): void
    {
        DB::table('campaigns')->where('id', $this->cd)->update(['whatsapp_enabled' => true]);
        $user = $this->eventUser($this->cd, ['view.votantes', 'view.admin', 'send.whatsapp']);
        $this->assertTrue($this->feature($user));
        // The page itself is covered by CampaignAdminTest (this scenario has no WhatsApp tables): the gate lets it through.
        $this->actingAs($user)->postJson('/admin/whatsapp/prepare', [])->assertStatus(422);
    }

    public function test_an_admin_without_the_permission_has_no_menu_and_gets_403(): void
    {
        DB::table('campaigns')->where('id', $this->cd)->update(['whatsapp_enabled' => true]);
        $user = $this->eventUser($this->cd, ['view.votantes', 'view.admin']);
        $this->assertFalse($this->feature($user));
        $this->actingAs($user)->getJson('/admin/whatsapp')->assertForbidden();
        $this->actingAs($user)->postJson('/admin/whatsapp/prepare', [])->assertForbidden();
    }

    public function test_no_menu_without_admin_or_without_whatsapp_in_the_group(): void
    {
        DB::table('campaigns')->where('id', $this->cd)->update(['whatsapp_enabled' => true]);
        $this->assertFalse($this->feature($this->eventUser($this->cd, ['view.votantes', 'send.whatsapp'])), 'Not an admin');

        DB::table('campaigns')->where('id', $this->cd)->update(['whatsapp_enabled' => false]);
        $this->assertFalse($this->feature($this->eventUser($this->cd, ['view.votantes', 'view.admin', 'send.whatsapp'])), 'Group without WhatsApp');
    }
}
