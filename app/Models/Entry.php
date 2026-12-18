<?php

namespace App\Models;

use App\BlogColumns;
use App\EntryLayout;
use App\EntryStatus;
use App\EntryType;
use App\Markdown;
use App\SiteAddress;
use Database\Factories\EntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use League\CommonMark\Extension\Attributes\AttributesExtension;

/**
 * A page, blog or blog post, written in Markdown.
 *
 * A blog is a page that lists its posts. Each post belongs to one blog, and its
 * path is the blog's path followed by the post's own slug, e.g. "news/v1-released".
 */
#[Fillable([
    'type',
    'title',
    'slug',
    'blog_id',
    'body',
    'layout',
    'show_title',
    'status',
    'published_at',
    'show_publish_date',
    'allow_comments',
    'nav_order',
    'menu_label',
    'posts_per_page',
    'posts_columns',
    'show_comments',
    'parent_id',
    'meta_description',
    'meta_keywords',
    'hide_from_search_engines',
    'featured_image',
    'author_id',
])]
class Entry extends Model
{
    /**
     * The path of the entry shown at the site's root address.
     */
    public const HOME_PATH = 'home';

    /**
     * How many posts a new blog lists per page: three full rows of three.
     */
    public const DEFAULT_POSTS_PER_PAGE = 9;

    /**
     * Paths no entry may take: those used by the app itself, and the folders
     * in public/, which the web server answers before the CMS sees the visit.
     * The site's top-level folders aren't here: the root .htaccess sends
     * those addresses to the CMS.
     *
     * @var list<string>
     */
    public const RESERVED_PATHS = ['admin', 'css', 'filament', 'fonts', 'forms', 'js', 'livewire', 'setup', 'storage', 'up', 'uploads'];

    /** @use HasFactory<EntryFactory> */
    use HasFactory;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'draft',
        'layout' => 'standard',
        'posts_columns' => 'automatic',
        'hide_from_search_engines' => false,
        'show_comments' => false,
        'allow_comments' => true,
    ];

    protected static function booted(): void
    {
        static::saving(function (Entry $entry): void {
            if ($entry->type !== EntryType::Post) {
                $entry->blog_id = null;
            }

            $entry->path = $entry->buildPath();

            // Published with no date: it's published now, which is its date from then on
            if ($entry->status === EntryStatus::Published && $entry->published_at === null) {
                $entry->published_at = now();
            }
        });

        static::saved(function (Entry $entry): void {
            if ($entry->type === EntryType::Blog && $entry->wasChanged('path')) {
                $entry->posts()->each(fn (Entry $post): bool => $post->save());
            }
        });

        // A published page that moves leaves a redirect behind, so old links and
        // search results still find it.
        static::updated(function (Entry $entry): void {
            if ($entry->wasChanged('path') && $entry->getRawOriginal('status') === EntryStatus::Published->value) {
                Redirect::forMovedPage((string) $entry->getRawOriginal('path'), $entry->path);
            }
        });

        // The home page can't go (the site's main address would have nothing), nor can a blog with posts
        static::deleting(function (Entry $entry): bool {
            return ! $entry->isHomePage() && ! $entry->posts()->exists();
        });
    }

    /**
     * Saved in one transaction, because a blog that moves re-saves its posts:
     * if one of them can't move, the blog and every post stay where they were.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return DB::transaction(fn (): bool => parent::save($options));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => EntryType::class,
            'status' => EntryStatus::class,
            'layout' => EntryLayout::class,
            'show_title' => 'boolean',
            'published_at' => 'datetime',
            'show_publish_date' => 'boolean',
            'hide_from_search_engines' => 'boolean',
            'show_comments' => 'boolean',
            'allow_comments' => 'boolean',
            'nav_order' => 'integer',
            'posts_per_page' => 'integer',
            'posts_columns' => BlogColumns::class,
        ];
    }

    /**
     * Build the URL path for the given slug, as it would be for this entry.
     */
    public function buildPath(?string $slug = null): string
    {
        $slug ??= $this->slug;

        if ($this->type !== EntryType::Post || $this->blog_id === null) {
            return $slug;
        }

        $blogPath = Entry::query()->whereKey($this->blog_id)->value('path');

        return $blogPath.'/'.$slug;
    }

    /**
     * Whether this is the home page, shown at the site's main address. Its
     * slug, type and existence are locked, as the footer module's are.
     */
    public function isHomePage(): bool
    {
        return $this->exists && $this->getRawOriginal('path') === self::HOME_PATH;
    }

    /**
     * The address of the entry on the public site.
     */
    public function url(): string
    {
        return $this->path === self::HOME_PATH ? url('/') : url($this->path);
    }

    /**
     * The entry's one true address, for search engines, sharing and feeds:
     * the same as url(), but on the site's main domain (see
     * SiteAddress::canonicalRoot()). The home page's ends in a slash, which a
     * site in a folder needs ("/site" is redirected to "/site/"). A blog's
     * later pages keep their number.
     */
    public function canonicalUrl(int $page = 1): string
    {
        $address = SiteAddress::canonicalRoot().'/'.($this->path === self::HOME_PATH ? '' : $this->path);

        return $page > 1 ? $address.'?page='.$page : $address;
    }

    /**
     * The address of a blog's RSS feed, on the site's main domain.
     */
    public function feedUrl(): string
    {
        return SiteAddress::canonicalRoot().'/'.$this->path.'/feed.xml';
    }

    /**
     * The published blogs, whose feeds every page points to so browsers and
     * feed readers can find them.
     *
     * @return Collection<int, Entry>
     */
    public static function blogsWithFeeds(): Collection
    {
        return self::query()
            ->published()
            ->where('type', EntryType::Blog)
            ->orderBy('title')
            ->get(['id', 'type', 'title', 'path']);
    }

    /**
     * Whether the title shows at the top of the page. Every layout shows it
     * except Landing, which shows it only when the page's switch is on;
     * otherwise it's still there for search engines and screen readers.
     */
    public function showsTitle(): bool
    {
        return $this->layout?->showsTitle() !== false || (bool) $this->show_title;
    }

    /**
     * Whether the publish date is shown on the page itself (and, for a post,
     * in its blog's list): as chosen in the editor, or else by its type, as
     * posts traditionally show one and pages, which rarely change, don't.
     */
    public function showsPublishDate(): bool
    {
        return $this->show_publish_date ?? self::showsPublishDateByDefault($this->type);
    }

    /**
     * Whether a new entry of this type shows its publish date until it's set otherwise.
     */
    public static function showsPublishDateByDefault(?EntryType $type): bool
    {
        return $type === EntryType::Post;
    }

    /**
     * The body as HTML, with its shortcodes filled in. A leading "# Heading" is
     * dropped, because the page title is already shown above the content.
     */
    public function bodyHtml(): string
    {
        $markdown = preg_replace('/^\s*#\s+.+?(\r?\n)+/', '', (string) $this->body, 1);

        return self::withFirstImageLoadingAtOnce(Markdown::toHtml($markdown, withBlocks: true));
    }

    /**
     * The first picture in the content is often the first thing visitors see,
     * so it isn't left for the browser to fetch late, as the rest are.
     */
    private static function withFirstImageLoadingAtOnce(string $html): string
    {
        return (string) preg_replace_callback(
            '/<img\b[^>]*>/i',
            fn (array $image): string => str_replace(' loading="lazy"', '', $image[0]),
            $html,
            1,
        );
    }

    /**
     * How much of the body is read for an excerpt at first, then next, in
     * characters, before falling back to all of it.
     *
     * @var list<int>
     */
    private const EXCERPT_READ_LENGTHS = [1500, 6000];

    /**
     * The first three sentences of the body as plain text, for blog feeds.
     *
     * Only the start of the body is converted when it's enough, as converting a
     * long post whole takes most of a blog page's time. The start ends at a
     * paragraph break, and counts only if it holds a fourth sentence, so its
     * first three are whole and the excerpt is the same as from the full body.
     * Reference links ([text][name]) can be defined anywhere, so a body with
     * any is always read whole.
     */
    public function excerpt(): string
    {
        $body = (string) $this->body;

        if (! preg_match('/^ {0,3}\[[^\]]+\]:/m', $body)) {
            foreach (self::EXCERPT_READ_LENGTHS as $length) {
                if (! preg_match('/\n[ \t]*\r?\n/', $body, $paragraphBreak, PREG_OFFSET_CAPTURE, min($length, strlen($body)))) {
                    break;
                }

                $sentences = self::sentencesIn(substr($body, 0, $paragraphBreak[0][1]));

                if (count($sentences) > 3) {
                    return implode(' ', array_slice($sentences, 0, 3));
                }
            }
        }

        return implode(' ', array_slice(self::sentencesIn($body), 0, 3));
    }

    /**
     * Some Markdown as plain text, split into sentences: without headings,
     * images or shortcodes, and with each file link as its text.
     *
     * @return list<string>
     */
    private static function sentencesIn(string $markdown): array
    {
        // A file link reads as its text, e.g. "Download our menu", so the sentence stays whole
        $markdown = preg_replace_callback('/\[file:([^\]]+)\]/i', function (array $match): string {
            $options = Markdown::fileOptions($match[1]);

            return $options['text'] ?? $options['file'];
        }, $markdown);

        $markdown = preg_replace([
            '/!\[.*?\]\(.*?\)/',
            '/^#+\s+.*$/m',
            '/\[(module|card|cards|youtube|image|slider|form|social):[^\]]*\]/i',
        ], '', $markdown);

        $text = trim(html_entity_decode(strip_tags(Str::markdown($markdown, extensions: [new AttributesExtension])), ENT_QUOTES, 'UTF-8'));

        return $text === '' ? [] : (preg_split('/(?<=[.?!])\s+/u', $text) ?: []);
    }

    /**
     * The files or addresses of the images in some content, in the order they
     * appear, placed with [image:...] or ![description](...).
     *
     * @return list<string>
     */
    public static function imageReferencesIn(?string $body): array
    {
        preg_match_all('/\[image:\s*([^|\]]+)|!\[[^\]]*\]\(\s*([^)\s]+)/i', (string) $body, $matches, PREG_SET_ORDER);

        return array_values(array_filter(array_map(
            fn (array $match): string => trim($match[2] ?? '') ?: trim($match[1]),
            $matches,
        )));
    }

    /**
     * The library images some content uses, in the order they first appear,
     * keyed by file name: the choices for a page's featured image.
     *
     * @return \Illuminate\Support\Collection<string, Image>
     */
    public static function libraryImagesIn(?string $body): \Illuminate\Support\Collection
    {
        $names = collect(self::imageReferencesIn($body))
            ->reject(fn (string $reference): bool => (bool) preg_match('#^https?://#i', $reference))
            ->map(fn (string $reference): ?string => Image::nameFromReference($reference))
            ->filter()
            ->unique()
            ->values();

        $images = Image::query()->whereIn('filename', $names)->get()->keyBy('filename');

        return $names->filter(fn (string $name): bool => $images->has($name))
            ->mapWithKeys(fn (string $name): array => [$name => $images->get($name)]);
    }

    /**
     * The image that stands for this page or post when it's shared and in its
     * blog's list: the featured image chosen for it, as long as the content
     * still uses it, otherwise the first image in the content.
     */
    public function featuredImageReference(): ?string
    {
        $references = self::imageReferencesIn($this->body);

        if (filled($this->featured_image)) {
            foreach ($references as $reference) {
                if (Image::nameFromReference($reference) === $this->featured_image) {
                    return $reference;
                }
            }
        }

        return $references[0] ?? null;
    }

    /**
     * The picture offered to social media when this page is shared, as a full
     * address with its size when known, or nothing if the content has none.
     *
     * @return array{url: string, width: ?int, height: ?int}|null
     */
    public function shareImage(): ?array
    {
        $reference = $this->featuredImageReference();

        if ($reference === null) {
            return null;
        }

        if (preg_match('#^https?://#i', $reference)) {
            return ['url' => $reference, 'width' => null, 'height' => null];
        }

        $image = Image::query()->where('filename', Image::nameFromReference($reference))->first();

        return $image === null ? null : [
            'url' => SiteAddress::canonicalOrigin().$image->url(),
            'width' => $image->width ?: null,
            'height' => $image->height ?: null,
        ];
    }

    /**
     * The post described for search engines as structured data (a schema.org
     * BlogPosting, written into the page as JSON-LD), so search results can
     * show its title, picture, date and author. The dates are left out when the
     * post hides its publish date, so search engines don't show what the site
     * doesn't. With no author on record, the site is named as the author.
     *
     * @param  array{url: string, width: ?int, height: ?int}|null  $image  the post's picture for sharing
     * @return array<string, mixed>
     */
    public function structuredData(?array $image, Theme $theme): array
    {
        $site = [
            '@type' => 'Organization',
            'name' => $theme->site_name,
            'url' => SiteAddress::canonicalRoot().'/',
        ];
        $showsDates = $this->showsPublishDate();
        $authorName = $this->author?->name;

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => $this->title,
            'url' => $this->canonicalUrl(),
            'mainEntityOfPage' => $this->canonicalUrl(),
            'image' => $image['url'] ?? null,
            'description' => filled($this->meta_description) ? $this->meta_description : null,
            'datePublished' => $showsDates ? ($this->published_at ?? $this->created_at)?->toAtomString() : null,
            'dateModified' => $showsDates ? $this->updated_at?->toAtomString() : null,
            'author' => filled($authorName) ? ['@type' => 'Person', 'name' => $authorName] : $site,
            'publisher' => array_filter([
                ...$site,
                'logo' => $theme->logoUrl() !== null ? SiteAddress::canonicalOrigin().$theme->logoUrl() : null,
            ]),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * The address of each post's featured (or else first) image, for the
     * pictures in a blog feed, keyed by post id. Library images are found in
     * one query; a post whose image isn't in the library (or has none) is left out.
     *
     * @param  iterable<Entry>  $posts
     * @return array<int, string>
     */
    public static function previewImageUrls(iterable $posts): array
    {
        $references = collect($posts)
            ->mapWithKeys(fn (Entry $post): array => [$post->id => $post->featuredImageReference()])
            ->filter();

        $images = Image::query()
            ->whereIn('filename', $references->map(fn (string $reference): ?string => Image::nameFromReference($reference))->filter()->unique()->values())
            ->get()
            ->keyBy('filename');

        return $references
            ->map(fn (string $reference): ?string => preg_match('#^https?://#i', $reference)
                ? $reference
                : $images->get((string) Image::nameFromReference($reference))?->url())
            ->filter()
            ->all();
    }

    /**
     * Published pages and blogs that are in the menu, with their children
     * nested under them in menu order.
     *
     * @return Collection<int, Entry>
     */
    public static function menu(): Collection
    {
        $items = self::query()
            ->published()
            ->whereNot('type', EntryType::Post)
            ->whereNotNull('nav_order')
            ->orderBy('nav_order')
            ->orderBy('title')
            ->get(['id', 'type', 'title', 'menu_label', 'path', 'parent_id', 'nav_order']);

        $itemsById = $items->keyBy('id');
        $childrenByParent = $items->groupBy('parent_id');

        foreach ($items as $item) {
            $item->setRelation('children', $childrenByParent->get($item->id, new Collection));
        }

        return $items
            ->filter(fn (Entry $item): bool => $item->parent_id === null || ! $itemsById->has($item->parent_id))
            ->values();
    }

    /**
     * The entry's name in menus: its short menu label if it has one, otherwise its title.
     */
    public function menuLabel(): string
    {
        return filled($this->menu_label) ? $this->menu_label : $this->title;
    }

    /**
     * Whether this menu item, or anything under it, is the given path.
     */
    public function isActiveFor(string $path): bool
    {
        return $this->path === $path
            || $this->children->contains(fn (Entry $child): bool => $child->isActiveFor($path));
    }

    /**
     * The blog a post belongs to.
     *
     * @return BelongsTo<Entry, $this>
     */
    public function blog(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'blog_id');
    }

    /**
     * The posts in a blog.
     *
     * @return HasMany<Entry, $this>
     */
    public function posts(): HasMany
    {
        return $this->hasMany(Entry::class, 'blog_id');
    }

    /**
     * The comments service's code for this post, with {post-url} and
     * {post-id} filled in so each post has its own thread, or nothing when the
     * post shows no comments. Its blog's switch and its own must both be on,
     * and a comments code pasted on the Analytics screen. The id never changes,
     * so a post that moves keeps its comments.
     */
    public function commentsHtml(): ?string
    {
        if ($this->type !== EntryType::Post || ! $this->allow_comments || ! $this->blog?->show_comments) {
            return null;
        }

        $code = AnalyticsSettings::current()->comments_code;

        if (blank($code)) {
            return null;
        }

        return strtr($code, [
            '{post-url}' => $this->canonicalUrl(),
            '{post-id}' => (string) $this->id,
        ]);
    }

    /**
     * The published post before this one in its blog: the next older one, in
     * the order the blog lists them, or nothing if this is the oldest.
     */
    public function previousPost(): ?Entry
    {
        return $this->adjacentPost(isNewer: false);
    }

    /**
     * The published post after this one in its blog: the next newer one, in
     * the order the blog lists them, or nothing if this is the newest.
     */
    public function nextPost(): ?Entry
    {
        return $this->adjacentPost(isNewer: true);
    }

    /**
     * The published post next to this one in its blog, older or newer, by the
     * date the blog lists them by. Posts with the same date are taken in the
     * order they were added, so none is skipped.
     */
    private function adjacentPost(bool $isNewer): ?Entry
    {
        if ($this->type !== EntryType::Post || $this->blog_id === null) {
            return null;
        }

        $date = $this->published_at ?? $this->created_at;
        $operator = $isNewer ? '>' : '<';
        $direction = $isNewer ? 'asc' : 'desc';

        return Entry::query()
            ->where('blog_id', $this->blog_id)
            ->published()
            ->where(function (Builder $query) use ($date, $operator): void {
                $query->whereRaw("coalesce(published_at, created_at) {$operator} ?", [$date])
                    ->orWhere(function (Builder $query) use ($date, $operator): void {
                        $query->whereRaw('coalesce(published_at, created_at) = ?', [$date])
                            ->where('id', $operator, $this->id);
                    });
            })
            ->orderByRaw("coalesce(published_at, created_at) {$direction}")
            ->orderBy('id', $direction)
            ->first(['id', 'title', 'path']);
    }

    /**
     * The user who wrote the entry.
     *
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * The entry this one sits under in the navigation menu.
     *
     * @return BelongsTo<Entry, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Entry::class, 'parent_id');
    }

    /**
     * The entries that sit under this one in the navigation menu.
     *
     * @return HasMany<Entry, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Entry::class, 'parent_id');
    }

    /**
     * The ids of everything under this entry: its children, theirs in turn,
     * and a blog's posts. None of them can be its parent, or the menu would
     * loop and leave them all out.
     *
     * @return list<int>
     */
    public function descendantIds(): array
    {
        $found = [];
        $level = [$this->getKey()];

        while ($level !== []) {
            $level = Entry::query()
                ->where(fn (Builder $query) => $query->whereIn('parent_id', $level)->orWhereIn('blog_id', $level))
                ->whereKeyNot([$this->getKey(), ...$found])
                ->pluck('id')
                ->all();
            $found = [...$found, ...$level];
        }

        return $found;
    }

    /**
     * Whether the entry is published and its publish date has arrived: the
     * published() scope's test, for an entry that's already loaded.
     */
    public function isPublished(): bool
    {
        return $this->status === EntryStatus::Published
            && ($this->published_at === null || $this->published_at->lte(now()));
    }

    /**
     * Whether visitors can see the entry on the site: it's published, and so
     * is the blog of a post.
     */
    public function isVisibleToVisitors(): bool
    {
        if (! $this->isPublished()) {
            return false;
        }

        return $this->type !== EntryType::Post || $this->blog?->isPublished() === true;
    }

    /**
     * What a signed-in admin is told when viewing an entry visitors can't see
     * yet, or nothing when visitors can see it.
     */
    public function previewNotice(): ?string
    {
        if ($this->isVisibleToVisitors()) {
            return null;
        }

        $kind = strtolower($this->type->getLabel());

        if ($this->status === EntryStatus::Draft) {
            return "This {$kind} is a draft, so visitors can't see it.";
        }

        if (! $this->isPublished()) {
            $appearsAt = Theme::localTime($this->published_at)->format('F j, Y \\a\\t g:i a');

            return "This {$kind} will appear on the site on {$appearsAt}.";
        }

        return "This post's blog isn't on the site yet, so visitors can't see the post.";
    }

    /**
     * Only entries that are published and whose publish date has arrived.
     */
    #[Scope]
    protected function published(Builder $query): Builder
    {
        return $query->where('status', EntryStatus::Published)
            ->where(function (Builder $query): void {
                $query->whereNull('published_at')->orWhere('published_at', '<=', now());
            });
    }
}
