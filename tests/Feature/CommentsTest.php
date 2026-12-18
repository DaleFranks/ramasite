<?php

namespace Tests\Feature;

use App\EntryType;
use App\Filament\Pages\Analytics;
use App\Filament\Resources\Entries\Pages\CreateEntry;
use App\Filament\Resources\Entries\Pages\EditEntry;
use App\Models\AnalyticsSettings;
use App\Models\Entry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CommentsTest extends TestCase
{
    use RefreshDatabase;

    private const COMMENTS_CODE = '<div id="disqus_thread"></div><script>var disqus_config = function () { this.page.url = "{post-url}"; this.page.identifier = "{post-id}"; };</script>';

    private Entry $blog;

    protected function setUp(): void
    {
        parent::setUp();

        AnalyticsSettings::current()->update(['comments_code' => self::COMMENTS_CODE]);
        $this->blog = Entry::factory()->blog()->published()->create(['slug' => 'news', 'title' => 'News', 'show_comments' => true]);
    }

    public function test_a_post_shows_the_comments_below_the_back_link_with_its_address_and_number_filled_in(): void
    {
        $post = Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch']);

        $this->get('/news/launch')
            ->assertOk()
            ->assertSeeInOrder(['Back to News', '<section class="post-comments" aria-label="Comments">', '<div id="disqus_thread">'], false)
            ->assertSee('this.page.url = "'.url('news/launch').'"', false)
            ->assertSee('this.page.identifier = "'.$post->id.'"', false)
            ->assertDontSee('{post-url}', false)
            ->assertDontSee('{post-id}', false);
    }

    public function test_a_blog_shows_no_comments_until_its_switch_is_on(): void
    {
        $blog = Entry::factory()->blog()->published()->create(['slug' => 'updates']);
        Entry::factory()->post($blog)->published()->create(['slug' => 'launch']);

        $this->get('/updates/launch')->assertOk()->assertDontSee('post-comments', false);
    }

    public function test_a_post_can_leave_the_comments_out(): void
    {
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch', 'allow_comments' => false]);

        $this->get('/news/launch')->assertOk()->assertDontSee('post-comments', false);
    }

    public function test_nothing_is_shown_without_comments_code(): void
    {
        AnalyticsSettings::current()->update(['comments_code' => null]);
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch']);

        $this->get('/news/launch')->assertOk()->assertDontSee('post-comments', false);
    }

    public function test_comments_are_shown_to_signed_in_admins_and_with_tracking_turned_off(): void
    {
        AnalyticsSettings::current()->update(['tracking_off' => true]);
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch']);

        $this->get('/news/launch')->assertSee('disqus_thread', false);

        $this->actingAs(User::factory()->create());
        $this->get('/news/launch')->assertSee('disqus_thread', false);
    }

    public function test_previews_show_no_comments(): void
    {
        $this->actingAs(User::factory()->create());
        Entry::factory()->post($this->blog)->create(['slug' => 'draft']);

        $this->get('/news/draft')->assertOk()->assertDontSee('disqus_thread', false);
    }

    public function test_the_blog_page_and_other_pages_show_no_comments(): void
    {
        Entry::factory()->published()->create(['slug' => 'about', 'show_comments' => true]);

        $this->get('/news')->assertOk()->assertDontSee('disqus_thread', false);
        $this->get('/about')->assertOk()->assertDontSee('disqus_thread', false);
    }

    public function test_the_comments_code_is_saved_on_the_analytics_screen(): void
    {
        AnalyticsSettings::current()->update(['comments_code' => null]);
        $this->actingAs(User::factory()->create());

        Livewire::test(Analytics::class)
            ->fillForm(['comments_code' => self::COMMENTS_CODE])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::COMMENTS_CODE, AnalyticsSettings::current()->comments_code);
    }

    public function test_the_blog_switch_is_offered_only_for_blogs_and_says_when_there_is_no_code(): void
    {
        AnalyticsSettings::current()->update(['comments_code' => null]);
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateEntry::class)
            ->fillForm(['type' => EntryType::Page->value])
            ->assertFormFieldHidden('show_comments')
            ->fillForm(['type' => EntryType::Blog->value, 'title' => 'Updates'])
            ->assertFormFieldVisible('show_comments')
            ->assertSee('No comments code yet')
            ->fillForm(['show_comments' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(Entry::query()->where('slug', 'updates')->sole()->show_comments);
    }

    public function test_the_post_switch_is_offered_only_for_posts_and_says_when_the_blog_has_comments_off(): void
    {
        $quietBlog = Entry::factory()->blog()->published()->create(['slug' => 'updates']);
        $post = Entry::factory()->post($quietBlog)->published()->create();
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateEntry::class)
            ->fillForm(['type' => EntryType::Page->value])
            ->assertFormFieldHidden('allow_comments');

        Livewire::test(EditEntry::class, ['record' => $post->getRouteKey()])
            ->assertFormFieldVisible('allow_comments')
            ->assertSchemaStateSet(['allow_comments' => true])
            ->assertSee('Comments are off for this whole blog')
            ->fillForm(['blog_id' => $this->blog->id])
            ->assertSee('Switch off to leave them out of this one post')
            ->fillForm(['allow_comments' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($post->fresh()->allow_comments);
    }
}
