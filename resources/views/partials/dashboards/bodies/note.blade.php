{{-- Free Markdown text; raw HTML and unsafe links are dropped (DashboardWidget::bodyHtml). --}}
@if (trim($widget->body()) !== '')
    <div class="prose prose-sm prose-zinc max-w-none px-4 py-3 dark:prose-invert prose-a:text-emerald-700 dark:prose-a:text-emerald-400" data-test="widget-note">
        {!! $widget->bodyHtml() !!}
    </div>
@else
    <p class="px-4 py-6 text-center text-sm text-zinc-500">{{ __('This note is empty.') }}</p>
@endif
