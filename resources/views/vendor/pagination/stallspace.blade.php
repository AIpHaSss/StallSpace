<div class="stallspace-pagination">
    <p class="stallspace-pagination-summary" role="status">
        Showing {{ $paginator->firstItem() ?? 0 }}&ndash;{{ $paginator->lastItem() ?? 0 }}
        of {{ number_format($paginator->total()) }} {{ $recordLabel ?? 'records' }}
    </p>

    @if ($paginator->hasPages())
        @php
            $startPage = max(1, $paginator->currentPage() - 1);
            $endPage = min($paginator->lastPage(), $paginator->currentPage() + 1);
            $ariaLabel = $ariaLabel ?? 'Pagination';
        @endphp

        <nav class="stallspace-pager" role="navigation" aria-label="{{ $ariaLabel }}">
            @if ($paginator->onFirstPage())
                <span class="disabled" aria-disabled="true">Previous</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" rel="prev">Previous</a>
            @endif

            @if ($startPage > 1)
                <a href="{{ $paginator->url(1) }}" aria-label="Page 1">1</a>
                @if ($startPage > 2)
                    @if ($startPage === 3)
                        <a href="{{ $paginator->url(2) }}" aria-label="Page 2">2</a>
                    @else
                        <span class="ellipsis" aria-hidden="true">&hellip;</span>
                    @endif
                @endif
            @endif

            @foreach ($paginator->getUrlRange($startPage, $endPage) as $page => $url)
                @if ($page == $paginator->currentPage())
                    <span class="current" aria-current="page">{{ $page }}</span>
                @else
                    <a href="{{ $url }}" aria-label="Page {{ $page }}">{{ $page }}</a>
                @endif
            @endforeach

            @if ($endPage < $paginator->lastPage())
                @if ($endPage < $paginator->lastPage() - 1)
                    @if ($endPage === $paginator->lastPage() - 2)
                        <a
                            href="{{ $paginator->url($paginator->lastPage() - 1) }}"
                            aria-label="Page {{ $paginator->lastPage() - 1 }}"
                        >{{ $paginator->lastPage() - 1 }}</a>
                    @else
                        <span class="ellipsis" aria-hidden="true">&hellip;</span>
                    @endif
                @endif
                <a
                    href="{{ $paginator->url($paginator->lastPage()) }}"
                    aria-label="Page {{ $paginator->lastPage() }}"
                >{{ $paginator->lastPage() }}</a>
            @endif

            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" rel="next">Next</a>
            @else
                <span class="disabled" aria-disabled="true">Next</span>
            @endif
        </nav>
    @endif
</div>
