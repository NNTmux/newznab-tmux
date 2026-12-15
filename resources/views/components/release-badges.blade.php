@props(['result'])

@php
    $reportedCount = (int) ($result->total_report_count ?? $result->report_count ?? 0);
    $responseCount = (int) ($result->report_response_count ?? 0);
@endphp

<div class="release-badges flex flex-wrap items-center gap-2 empty:hidden">
    @if($reportedCount > 0)
        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-orange-100 dark:bg-orange-900 text-orange-800 dark:text-orange-200"
              title="Reported: {{ $result->all_report_reasons ?? \App\Models\ReleaseReport::reasonKeysToLabels($result->report_reasons ?? '') }} | Original report: {{ $result->latest_report_reason ?? 'Unknown' }} - {{ $result->latest_report_description ?? 'No additional report details were provided.' }}">
            <i aria-hidden="true" class="fas fa-flag mr-1"></i> Reported ({{ $reportedCount }})
        </span>
    @endif
    @if($responseCount > 0)
        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-primary-100 dark:bg-primary-900 text-primary-800 dark:text-primary-200"
              title="Staff response available on release details">
            <i aria-hidden="true" class="fas fa-reply mr-1"></i> Response
        </span>
    @endif
    @if(!empty($result->failed_count) && $result->failed_count > 0)
        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-danger-100 dark:bg-danger-900 text-danger-800 dark:text-danger-200"
              title="{{ $result->failed_count }} user(s) reported download failure">
            <i aria-hidden="true" class="fas fa-exclamation-triangle mr-1"></i> Failed ({{ $result->failed_count }})
        </span>
    @endif
    <div class="release-inspection-actions" role="group" aria-label="Release tools" data-viewer-release="{{ $result->searchname ?? '' }}">
        @if(isset($result->haspreview) && $result->haspreview == 1)
            <button type="button"
                    data-viewer-tool="preview" aria-haspopup="dialog"
                    class="preview-badge release-inspection-actions__button release-inspection-actions__preview"
                    data-guid="{{ $result->guid }}"
                    data-image-url="{{ getImageAssetUrl('preview', $result->guid . '_thumb') }}"
                    title="View preview image">
                <i aria-hidden="true" class="fas fa-image"></i> Preview
            </button>
        @endif
        @if(isset($result->jpgstatus) && $result->jpgstatus == 1)
            <button type="button"
                    data-viewer-tool="sample" aria-haspopup="dialog"
                    class="sample-badge release-inspection-actions__button release-inspection-actions__sample"
                    data-guid="{{ $result->guid }}"
                    data-image-url="{{ getImageAssetUrl('sample', $result->guid . '_thumb') }}"
                    title="View sample image">
                <i aria-hidden="true" class="fas fa-images"></i> Sample
            </button>
        @endif
        @if(!empty($result->videos_id) && (int) $result->videos_id > 0)
            <a href="{{ url('/series/' . $result->videos_id) }}"
               class="release-inspection-actions__button release-inspection-actions__series"
               title="View full series">
                <i aria-hidden="true" class="fas fa-tv"></i> View Series
            </a>
        @endif
        @if(isset($result->reid) && $result->reid != null)
            <button type="button"
                    data-viewer-tool="media" aria-haspopup="dialog"
                    class="mediainfo-badge release-inspection-actions__button release-inspection-actions__media"
                    data-release-id="{{ $result->id }}"
                    title="View media info">
                <i aria-hidden="true" class="fas fa-info-circle"></i> Media Info
            </button>
        @endif
        @if(isset($result->nfostatus) ? (int) $result->nfostatus === 1 : !empty($result->nfoid))
            <button type="button"
                    data-viewer-tool="nfo" aria-haspopup="dialog"
                    class="nfo-badge release-inspection-actions__button release-inspection-actions__nfo"
                    data-guid="{{ $result->guid }}"
                    title="View NFO file">
                <i aria-hidden="true" class="fas fa-file-alt"></i> NFO
            </button>
        @endif
        {{ $slot }}
    </div>
</div>
