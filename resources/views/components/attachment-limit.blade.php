@props(['employeeId'])
{{-- Info limit Supporting documents; appraisal.js membaca limit dari data attribute ini --}}
@php
    $limit = \App\Support\AppraisalUploadLimit::for($employeeId);
@endphp
<small id="totalSizeInfo" class="text-muted d-block mt-1" data-total-mb="{{ $limit->totalMb }}" data-per-save-mb="{{ $limit->perSaveMb }}">Total: 0 B / {{ $limit->totalMb }} MB</small>
@if ($limit->perSaveMb)
    <small class="text-muted d-block">{{ __('Max new files per save', ['size' => $limit->perSaveMb]) }}</small>
@endif
