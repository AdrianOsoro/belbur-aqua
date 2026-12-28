<?php

use App\Models\SourceReading;
use App\Models\User;
use App\Services\SourceReadingService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'Africa/Nairobi'));
    $this->agent = User::factory()->create(['role' => 'METER_AGENT', 'active' => true]);
    // The live borehole's readings: no opening reading, so June is its starting point; about 2,000 m³ a month.
    foreach (['2026-06-01' => '14544', '2026-07-01' => '16514', '2026-08-01' => '18061', '2026-09-01' => '20106', '2026-10-01' => '22107'] as $period => $value) {
        app(SourceReadingService::class)->recordMonth(['EXTRACTION' => $value], Carbon::parse($period), Carbon::parse($period)->addMonth()->addDay(), $this->agent);
    }
    app(SourceReadingService::class)->recordMonth(['BULK_SUPPLY' => '1243'], Carbon::parse('2026-10-01'), Carbon::parse('2026-11-02'), $this->agent);
    $this->actingAs($this->agent);
});

it('asks for a second look at a reading far above the meter\'s usual month, before and when saving', function () {
    // One digit too many: 238,821 for 23,882.
    $page = Livewire::test('meter-readings.source-readings')
        ->set('values.EXTRACTION', '238821')
        ->call('review')
        ->assertHasErrors('checkedUnusual')
        ->assertNotDispatched('modal-show')
        // Usual: the last three months, 1,547, 2,045 and 2,001 m³ (June is the starting point).
        ->assertSee('Borehole: 216,714 m³ this month is more than three times its usual 1,864 m³.');
    expect(SourceReading::query()->whereDate('period', '2026-11-01')->exists())->toBeFalse();

    // The service refuses it too, unless the reading was checked.
    expect(fn () => app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '238821'], Carbon::parse('2026-11-01'), now(), $this->agent))
        ->toThrow(ValidationException::class);

    // Ticked after checking the dial: it goes to the confirmation and saves.
    $page->set('checkedUnusual', true)->call('review')->assertHasNoErrors()->call('save');
    expect(SourceReading::query()->whereDate('period', '2026-11-01')->value('reading_value'))->toBe('238821.0000');
});

it('lets an ordinary month through without a second look, and asks again when the number changes', function () {
    Livewire::test('meter-readings.source-readings')
        ->set('values.EXTRACTION', '238821')->call('review')->set('checkedUnusual', true)
        ->set('values.EXTRACTION', '23882')->assertSet('checkedUnusual', false)
        ->call('review')->assertHasNoErrors();
});

it('refuses a reading lower than last month\'s at Review, once, with the number as it reads on the dial', function () {
    $page = Livewire::test('meter-readings.source-readings')
        ->set('values.BULK_SUPPLY', '1200')
        ->call('review')
        ->assertHasErrors('values.BULK_SUPPLY')
        ->assertSee('Bulk supply (Gichobo / Ng\'ondu): this is lower than the October 2026 reading (1,243). Meter readings only go up; check the number.')
        ->assertNotDispatched('modal-show');
    // Once under the field (the other copy is inside the closed confirmation, for errors at save time).
    expect(substr_count($page->html(), 'this is lower than the October 2026 reading'))->toBe(2);
});

it('says in the confirmation which meters are not being read this month', function () {
    Livewire::test('meter-readings.source-readings')
        ->set('values.EXTRACTION', '23882')->set('values.BULK_SUPPLY', '1650')
        ->call('review')->assertHasNoErrors()
        ->assertSeeInOrder(['Save these readings for November 2026?', 'Borehole', '23,882', 'Domestic homestead', 'Not read. It can be added later']);
});

it('shows a meter\'s first reading as its starting point, and volumes without a trailing .0', function () {
    $page = Livewire::test('meter-readings.source-readings')
        ->assertSeeInOrder(['Oct 2026', '2,001 m³', 'Reading 22,107'])
        ->assertSeeInOrder(['Jun 2026', 'Starting point', 'Reading 14,544'])
        // Nowhere is the starting point given as water used.
        ->assertDontSee('14,544.0 m³')->assertDontSee('14,544 m³');
    // (The graphs' own tables print every figure to one decimal.)
    expect(explode('id="source-history"', $page->html())[1])->toContain('2,001 m³')->not->toContain('2,001.0 m³')
        // Plain writing in the list: the meter's boxes are for entering a reading.
        ->not->toContain('meter-register');
});

it('keeps an optional photo with each reading, served to staff', function () {
    Storage::fake('reading-photos');
    // On the real clock: Livewire treats an upload whose file looks a day old as expired, and the clock moved
    // ahead made every test upload look old.
    $this->travelBack();

    Livewire::test('meter-readings.source-readings')
        ->set('month', '2026-11')->set('readOn', now()->toDateString())
        ->set('values.EXTRACTION', '23882')
        ->set('photos.EXTRACTION', UploadedFile::fake()->image('borehole.jpg', 40, 30))
        ->call('review')->assertHasNoErrors()->call('save')->assertHasNoErrors();

    $reading = SourceReading::query()->whereDate('period', '2026-11-01')->sole();
    expect($reading->photo_path)->toStartWith('source/2026/11/');
    Storage::disk('reading-photos')->assertExists($reading->photo_path);
    $this->get(route('readings.source.photo', $reading))->assertOk();
    Livewire::test('meter-readings.source-readings')->assertSee(route('readings.source.photo', $reading), false);
});

it('draws whole readings with a red box after the point, so 22,107 is not taken for 221.07', function () {
    $whole = $this->blade('<x-ui.meter-register value="22107.0000" decimals="1" />')->__toString();
    expect(substr_count($whole, 'meter-register__cell--fraction'))->toBe(1)->and($whole)->toContain('22,107 cubic metres');
    // Every decimal recorded is still shown, and customer meters are drawn as before.
    expect(substr_count($this->blade('<x-ui.meter-register value="6.1234" decimals="1" />')->__toString(), 'meter-register__cell--fraction'))->toBe(4)
        ->and($this->blade('<x-ui.meter-register value="22107.0000" />')->__toString())->not->toContain('meter-register__cell--fraction');
});

it('graphs the water through each meter, before the form for an administrator and after it for an agent', function () {
    $graphs = fn ($page) => $page->assertSee('Water through each meter')
        ->assertSeeInOrder(['October 2026', '2% less than September'])
        // June is the borehole's starting point, not water; the bulk meter has only a starting point; two have nothing.
        ->assertSee('Borehole: water measured each month (m³)')->assertDontSee('June 2026 ·')
        ->assertSee('One reading so far. The graph starts with the next one.')->assertSee('No readings yet.');
    $graphs(Livewire::test('meter-readings.source-readings'))->assertSeeInOrder(['Enter readings', 'Water through each meter', 'Recent months'])->assertDontSee('See losses');

    $this->actingAs(User::factory()->create(['role' => 'ADMIN', 'active' => true]));
    $graphs(Livewire::test('meter-readings.source-readings'))->assertSeeInOrder(['Water through each meter', 'See losses', 'Enter readings', 'Recent months', 'Opening readings']);
});

it('says when a bar covers more than one month', function () {
    app(SourceReadingService::class)->recordMonth(['EXTRACTION' => '26107'], Carbon::parse('2026-12-01'), Carbon::parse('2026-12-02'), $this->agent, null, [], true);
    // November was not read: its water is in December's bar, which is not compared with one month's.
    Livewire::test('meter-readings.source-readings')->set('month', '2026-12')->assertSee('4,000 m³')->assertSee('December 2026 (2 months)')->assertDontSee('more than November');
});
