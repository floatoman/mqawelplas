<?php

namespace Tests\Feature;

use App\Filament\Resources\WhatsappMessageResource;
use App\Filament\Resources\WhatsappMessageResource\Pages\ListWhatsappMessages;
use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\User;
use App\Models\WhatsappContact;
use App\Models\WhatsappMessage;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * How the WhatsApp messages list shows the replies a person types to pick a project ("1", "٢") and the
 * "change project" command: aligned like the rest in Arabic, and with a label instead of an empty dash.
 */
class WhatsappMessageListDisplayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        app()->setLocale('ar');
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function message(string $text, array $overrides = []): WhatsappMessage
    {
        return new WhatsappMessage([...['type' => 'text', 'original_text' => $text, 'classification' => null], ...$overrides]);
    }

    public function test_a_text_with_no_letters_follows_the_page_language_instead_of_jumping_left(): void
    {
        $this->assertSame('rtl', WhatsappMessageResource::textDirection('1'));
        $this->assertSame('rtl', WhatsappMessageResource::textDirection('٢'));
        $this->assertSame('rtl', WhatsappMessageResource::textDirection('😀 12'));
        $this->assertSame('rtl', WhatsappMessageResource::textDirection(null));
        $this->assertSame('rtl', WhatsappMessageResource::textDirection('تم الانتهاء من 50 بالمية'));
        $this->assertSame('ltr', WhatsappMessageResource::textDirection('Slab poured today'));

        app()->setLocale('en');
        $this->assertSame('ltr', WhatsappMessageResource::textDirection('1'));
        app()->setLocale('ar');
    }

    public function test_project_choices_and_the_change_command_get_their_own_label(): void
    {
        $this->assertSame('project_choice', WhatsappMessageResource::controlKind($this->message('1')));
        $this->assertSame('project_choice', WhatsappMessageResource::controlKind($this->message(' ٢ ')));
        $this->assertSame('project_change', WhatsappMessageResource::controlKind($this->message('تغيير المشروع')));
        $this->assertSame('project_change', WhatsappMessageResource::controlKind($this->message('غير مشروع 2')));
        $this->assertSame('project_change', WhatsappMessageResource::controlKind($this->message('Change the project')));
    }

    public function test_real_reports_and_other_kinds_of_message_are_never_relabelled(): void
    {
        $this->assertNull(WhatsappMessageResource::controlKind($this->message('خلصنا 30 بالمية')));
        $this->assertNull(WhatsappMessageResource::controlKind($this->message('تغيير المشروع بسبب التأخير في التوريد')));
        $this->assertNull(WhatsappMessageResource::controlKind($this->message('1', ['classification' => 'update'])));   // the AI already classified it
        $this->assertNull(WhatsappMessageResource::controlKind($this->message('1', ['type' => 'voice'])));
        $this->assertNull(WhatsappMessageResource::controlKind($this->message('')));
        $this->assertNull(WhatsappMessageResource::controlKind($this->message('1234')));
    }

    public function test_the_list_shows_the_labels_and_right_to_left_cells(): void
    {
        $company = Company::create(['name' => 'WA List Test Co '.uniqid()]);
        $role = CompanyRole::create(['company_id' => $company->id, 'name' => 'wa-list-test', 'can_read_whatsapp_updates' => true, 'can_write_whatsapp_updates' => true, 'can_edit_whatsapp_updates' => true]);
        $user = User::factory()->create(['company_id' => $company->id, 'role_id' => $role->id]);
        $contact = WhatsappContact::create(['phone_number' => '96855577'.random_int(100, 999), 'first_seen_at' => now(), 'is_linked' => true, 'user_id' => $user->id, 'company_id' => $company->id]);

        $rows = [];
        foreach (['2', 'تغيير المشروع'] as $text) {
            $rows[] = WhatsappMessage::create([
                'wa_message_id' => 'wamid.list.'.uniqid(), 'whatsapp_contact_id' => $contact->id, 'user_id' => $user->id, 'company_id' => $company->id,
                'type' => 'text', 'original_text' => $text, 'status' => 'received', 'received_at' => now(),
            ]);
        }

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('company'));

        $component = Livewire::test(ListWhatsappMessages::class)
            ->assertCanSeeTableRecords($rows)
            ->assertSee('اختيار مشروع')
            ->assertSee('تغيير المشروع');

        // the cell that holds just "2" carries dir="rtl" (and not "auto", which would put it on the left)
        $this->assertMatchesRegularExpression('/dir="rtl"[^>]*>\s*(?:<[^>]+>\s*)*2\s*</u', $component->html());
        $this->assertDoesNotMatchRegularExpression('/dir="auto"[^>]*>\s*(?:<[^>]+>\s*)*2\s*</u', $component->html());
    }
}
