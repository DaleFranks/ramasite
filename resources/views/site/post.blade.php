<x-site.layout
    :title="$entry->title"
    :description="$entry->meta_description"
    :keywords="$entry->meta_keywords"
    :share-image="$entry->shareImage()"
    share-type="article"
    :article="$entry"
    :layout="$entry->layout"
    :canonical-url="$entry->canonicalUrl()"
    :preview-notice="$previewNotice"
    :hidden-from-search-engines="$entry->hide_from_search_engines"
    :edit-url="$editUrl"
    :current-path="$entry->blog->path"
>
    <h1 @class(['page-title', 'visually-hidden' => ! $entry->showsTitle()])>{{ $entry->title }}</h1>

    <x-site.publish-date :entry="$entry" />

    <article class="prose">
        {!! $entry->bodyHtml() !!}
    </article>

    <div class="post-footer">
        @if ($previousPost || $nextPost)
            <nav class="post-nav" aria-label="More posts">
                @if ($previousPost)
                    <a href="{{ $previousPost->url() }}" class="post-nav-link post-nav-previous" rel="prev">
                        <span class="post-nav-label">&laquo; Previous</span>
                        <span class="post-nav-title">{{ $previousPost->title }}</span>
                    </a>
                @endif
                @if ($nextPost)
                    <a href="{{ $nextPost->url() }}" class="post-nav-link post-nav-next" rel="next">
                        <span class="post-nav-label">Next &raquo;</span>
                        <span class="post-nav-title">{{ $nextPost->title }}</span>
                    </a>
                @endif
            </nav>
        @endif

        <a href="{{ $entry->blog->url() }}" class="back-link">&laquo; Back to {{ $entry->blog->title }}</a>
    </div>

    @if ($commentsHtml)
        <section class="post-comments" aria-label="Comments">
            {!! $commentsHtml !!}
        </section>
    @endif
</x-site.layout>
