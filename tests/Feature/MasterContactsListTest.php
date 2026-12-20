<?php

namespace Tests\Feature;

use App\Filament\Master\Resources\ContactResource\Pages\ListContacts;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Contact;
use App\Models\Master;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The master panel's Contacts list (messages from the website's contact form) must never crash
 * on a row it does not expect: the public form accepts whatever it is sent.
 * Runs against the dev database inside a rolled-back transaction, like the rest of this suite.
 */
class MasterContactsListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /** @return array<int, array{0: string|null}> */
    public static function purposes(): array
    {
        return [['registration'], ['consultation'], ['training'], ['other'], [null], [''], ['demo-request'], ['<b>x</b>']];
    }

    /** @dataProvider purposes */
    public function test_the_list_renders_whatever_purpose_a_row_has(?string $purpose): void
    {
        $contact = Contact::create(['name' => 'ListTest'.uniqid(), 'purpose' => $purpose, 'is_open' => false]);

        $this->actingAs(Master::first() ?? Master::factory()->create(), 'master');
        Filament::setCurrentPanel(Filament::getPanel('master'));

        Livewire::test(ListContacts::class)->searchTable($contact->name)->assertCanSeeTableRecords([$contact])->assertSuccessful();
    }

    public function test_the_public_form_keeps_known_purposes_and_drops_unknown_ones(): void
    {
        $post = fn (string $name, string $purpose) => $this->withoutMiddleware(VerifyCsrfToken::class)
            ->post('/submit-contact', ['name' => $name, 'email' => 'a@example.test', 'purpose' => $purpose, 'description' => 'x'])
            ->assertOk();

        $post('FormKnown'.uniqid(), 'training');
        $post('FormUnknown'.uniqid(), 'anything-else');

        $this->assertSame('training', Contact::where('name', 'like', 'FormKnown%')->latest('id')->value('purpose'));
        $this->assertNull(Contact::where('name', 'like', 'FormUnknown%')->latest('id')->value('purpose'));
    }
}
