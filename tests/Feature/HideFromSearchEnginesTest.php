<?php

namespace Tests\Feature;

use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Models\Entry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HideFromSearchEnginesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_are_listed_by_search_engines_unless_switched_off(): void
    {
        Entry::factory()->published()->create(['slug' => 'about']);

        $this->get('/about')
            ->assertOk()
            ->assertSee('<link rel="canonical" href="'.url('about').'">', false)
            ->assertDontSee('<meta name="robots"', false);
    }

    public function test_a_hidden_page_asks_search_engines_not_to_list_it_but_visitors_still_see_it(): void
    {
        Entry::factory()->published()->create(['slug' => 'thank-you', 'title' => 'Thanks for writing', 'hide_from_search_engines' => true, 'nav_order' => 1]);

        $this->get('/thank-you')
            ->assertOk()
            ->assertSee('Thanks for writing')
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertDontSee('rel="canonical"', false)
            ->assertSee('<meta property="og:url" content="'.url('thank-you').'">', false)
            ->assertSee('href="'.url('thank-you').'"', false);
    }

    public function test_a_hidden_draft_preview_still_asks_search_engines_not_to_follow_its_links(): void
    {
        $this->actingAs(User::factory()->create());
        Entry::factory()->create(['slug' => 'draft', 'hide_from_search_engines' => true]);

        $this->get('/draft')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }

    public function test_hidden_pages_blogs_and_posts_are_left_out_of_the_sitemap_but_a_hidden_blogs_posts_stay(): void
    {
        Entry::factory()->published()->create(['slug' => 'services']);
        Entry::factory()->published()->create(['slug' => 'thank-you', 'hide_from_search_engines' => true]);
        $blog = Entry::factory()->blog()->published()->create(['slug' => 'news', 'hide_from_search_engines' => true]);
        Entry::factory()->post($blog)->published()->create(['slug' => 'launch']);
        Entry::factory()->post($blog)->published()->create(['slug' => 'campaign', 'hide_from_search_engines' => true]);

        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertSee('<loc>'.url('services').'</loc>', false)
            ->assertSee('<loc>'.url('news/launch').'</loc>', false)
            ->assertDontSee('<loc>'.url('news').'</loc>', false)
            ->assertDontSee('thank-you')
            ->assertDontSee('campaign');
    }

    public function test_hidden_pages_are_not_blocked_in_robots_txt_so_search_engines_can_read_their_tag(): void
    {
        Entry::factory()->published()->create(['slug' => 'thank-you', 'hide_from_search_engines' => true]);

        $this->get('/robots.txt')
            ->assertOk()
            ->assertDontSee('thank-you');
    }

    public function test_a_hidden_post_stays_in_its_blogs_list_and_feed(): void
    {
        $blog = Entry::factory()->blog()->published()->create(['slug' => 'news']);
        Entry::factory()->post($blog)->published()->create(['slug' => 'campaign', 'title' => 'Spring campaign', 'hide_from_search_engines' => true]);

        $this->get('/news')->assertOk()->assertSee('Spring campaign');
        $this->get('/news/feed.xml')->assertOk()->assertSee('Spring campaign');
    }

    public function test_the_switch_is_saved_from_the_edit_screen(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateEntry::class)
            ->assertFormFieldVisible('hide_from_search_engines')
            ->fillForm(['title' => 'Thank you', 'hide_from_search_engines' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(Entry::query()->where('slug', 'thank-you')->sole()->hide_from_search_engines);
    }
}
