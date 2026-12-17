{{--
    Dropdown UoM + isian bebas untuk "Other" di form approval goal (atasan & On Behalf).
    Tampil / sembunyi dan required isian "Other" saat dropdown diganti: resources/js/goal-form.js.
    Params: $i (index KPI), $data (KPI), $uomOption, $isModified
--}}
@php
    $standardUoms = collect($uomOption)->flatten();
    $selectedUom = $data['uom'] ?? '';
    $customUom = trim((string) ($data['custom_uom'] ?? ''));

    if ($selectedUom === 'Other' && $customUom !== '' && $standardUoms->contains($customUom)) {
        // Isian "Other" ternyata satuan yang ada di daftar
        $selectedUom = $customUom;
        $customUom = '';
    } elseif ($selectedUom !== '' && ! $standardUoms->contains($selectedUom)) {
        // Data lama: satuan bebas tersimpan langsung di uom
        $customUom = $selectedUom;
        $selectedUom = 'Other';
    }
@endphp
<select class="form-select form-select-sm select2 max-w-full select-uom {{ $isModified ? 'is-modified' : '' }}"
    data-id="{{ $i }}"
    name="uom[]"
    id="uom{{ $i }}"
    title="Unit of Measure"
    required>
    <option value="">- Select -</option>
    @foreach ($uomOption as $label => $options)
        <optgroup label="{{ $label }}">
            @foreach ($options as $option)
                <option value="{{ $option }}" {{ $selectedUom === $option ? 'selected' : '' }}>{{ $option }}</option>
            @endforeach
        </optgroup>
    @endforeach
</select>
<input type="text" name="custom_uom[]" id="custom_uom{{ $i }}" class="form-control form-control-sm mt-2"
    value="{{ $selectedUom === 'Other' ? $customUom : '' }}" placeholder="Enter UoM"
    @if ($selectedUom === 'Other') required @else style="display: none;" @endif>
