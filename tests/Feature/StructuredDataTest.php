<?php

namespace Tests\Feature;

use App\Models\Entry;
use App\Models\Image;
use App\Models\Theme;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StructuredDataTest extends TestCase
{
    use RefreshDatabase;

    private Entry $blog;

    protected function setUp(): void
    {
        parent::setUp();

        Theme::current()->update(['site_name' => 'Acme Web']);
        $this->blog = Entry::factory()->blog()->published()->create(['slug' => 'news']);
    }

    public function test_a_post_describes_itself_to_search_engines(): void
    {
        Image::factory()->create(['filename' => 'launch.jpg', 'width' => 1200, 'height' => 800]);
        Theme::current()->update(['logo_path' => 'theme/logo.png']);
        $author = User::factory()->create(['name' => 'Dale Franks']);
        Entry::factory()->post($this->blog)->published()->create([
            'slug' => 'launch',
            'title' => 'We launched',
            'body' => "[image:launch.jpg]\n\nText.",
            'meta_description' => 'The new site is live.',
            'author_id' => $author->id,
            'published_at' => '2026-12-01 09:30:00',
            'updated_at' => '2026-12-02 10:00:00',
        ]);

        $this->assertSame([
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => 'We launched',
            'url' => url('news/launch'),
            'mainEntityOfPage' => url('news/launch'),
            'image' => url('uploads/images/launch.jpg'),
            'description' => 'The new site is live.',
            'datePublished' => '2026-12-01T09:30:00+00:00',
            'dateModified' => '2026-12-02T10:00:00+00:00',
            'author' => ['@type' => 'Person', 'name' => 'Dale Franks'],
            'publisher' => ['@type' => 'Organization', 'name' => 'Acme Web', 'url' => url('/').'/', 'logo' => url('uploads/theme/logo.png')],
        ], $this->structuredDataOn($this->get('/news/launch')));
    }

    public function test_a_post_with_no_picture_description_or_author_leaves_those_out_and_names_the_site_as_author(): void
    {
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch', 'body' => 'Text only.', 'meta_description' => null]);

        $data = $this->structuredDataOn($this->get('/news/launch'));

        $this->assertArrayNotHasKey('image', $data);
        $this->assertArrayNotHasKey('description', $data);
        $this->assertSame(['@type' => 'Organization', 'name' => 'Acme Web', 'url' => url('/').'/'], $data['author']);
        $this->assertSame(['@type' => 'Organization', 'name' => 'Acme Web', 'url' => url('/').'/'], $data['publisher']);
    }

    public function test_a_post_that_hides_its_publish_date_leaves_its_dates_out(): void
    {
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch', 'show_publish_date' => false]);

        $data = $this->structuredDataOn($this->get('/news/launch'));

        $this->assertArrayNotHasKey('datePublished', $data);
        $this->assertArrayNotHasKey('dateModified', $data);
    }

    public function test_pages_and_blogs_have_none(): void
    {
        Entry::factory()->published()->create(['slug' => 'about']);

        $this->get('/about')->assertOk()->assertDontSee('application/ld+json', false);
        $this->get('/news')->assertOk()->assertDontSee('application/ld+json', false);
    }

    public function test_previews_and_posts_hidden_from_search_engines_have_none(): void
    {
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'hidden', 'hide_from_search_engines' => true]);
        Entry::factory()->post($this->blog)->create(['slug' => 'draft']);

        $this->get('/news/hidden')->assertOk()->assertDontSee('application/ld+json', false);

        $this->actingAs(User::factory()->create());
        $this->get('/news/draft')->assertOk()->assertDontSee('application/ld+json', false);
    }

    public function test_a_title_cannot_close_the_script(): void
    {
        Entry::factory()->post($this->blog)->published()->create(['slug' => 'launch', 'title' => 'Tags </script><script>alert(1)</script> & more']);

        $response = $this->get('/news/launch');

        $response->assertDontSee('</script><script>alert(1)', false);
        $this->assertSame('Tags </script><script>alert(1)</script> & more', $this->structuredDataOn($response)['headline']);
    }

    /**
     * The structured data in a page, decoded.
     *
     * @return array<string, mixed>
     */
    private function structuredDataOn(TestResponse $response): array
    {
        $response->assertOk();
        $this->assertSame(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
