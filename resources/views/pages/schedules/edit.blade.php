@extends('layouts_.vertical', ['page_title' => 'Schedule'])

@section('css')
    @include('pages.schedules.partials.editor-style')
@endsection

@section('content')
    <!-- Begin Page Content -->
<div class="container-fluid">
    <div class="row">
        <div class="col-12 col-xl-8">
            <div class="card">
                <div class="card-header d-flex bg-white justify-content-between">
                    <h4 class="modal-title" id="viewFormEmployeeLabel">{{ $sublink }} {{ $link }}</h4>
                    <a href="{{ route('schedules') }}" type="button" class="btn btn-close"></a>
                </div>
                <div class="card-body">
                    <form id="scheduleForm" method="post" action="{{ route('update-schedule') }}">@csrf
                        @php
                            // Error selain join date (join date punya pesan sendiri di bawah field-nya)
                            $otherErrors = collect($errors->getMessages())->except(['start_join_date', 'last_join_date'])->flatten();
                        @endphp
                        @if ($otherErrors->isNotEmpty())
                            <div class="alert alert-danger py-2">
                                <ul class="mb-0 ps-3">
                                    @foreach ($otherErrors as $message)
                                        <li>{{ $message }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        <div class="row my-2">
                            <div class="mb-2 col-md-5">
                                <label class="form-label" for="name">Schedule Name</label>
                                <input type="text" class="form-control bg-light" placeholder="Enter name.." id="name" name="schedule_name" value="{{ $model->schedule_name }}" readonly>
                                <input type="hidden" class="form-control bg-light" placeholder="Enter name.." id="id_schedule" name="id_schedule" value="{{ $model->id }}" readonly>
                                <input type="hidden" id="event_type_s" name="event_type_s" value="{{ $model->event_type }}" readonly>
                            </div>
                            <div class="mb-2 col-md-4">
                                <label class="form-label" for="event_type">Event Type</label>
                                <input type="text" class="form-control bg-light" id="event_type" name="event_type" 
                                value="@if($model->event_type=='goals')Goals
                                @elseif($model->event_type=='schedulepa')Schedule PA
                                @elseif($model->event_type=='masterschedulepa')Master Schedule PA
                                @elseif($model->event_type=='masterschedulegoals')Master Schedule Goal Settings
                                @endif" readonly>
                            </div>
                            <div class="col-md-3">
                                <div class="mb-2">
                                    <label class="form-label" for="schedule_periode">Schedule Periode</label>
                                    <input type="text" class="form-control bg-light" id="schedule_periode" name="schedule_periode" value="{{ $model->schedule_periode }}" readonly>
                                </div>
                            </div>
                        </div>
                        <div id="nonmaster1" @if($hidediv=='1') style="display:none" @endif>
                            <div class="row my-2">
                                <div class="col-md-6">
                                    <div class="mb-2">
                                        <label class="form-label" for="employee_type">Employee Type</label>
                                        <input type="text" class="form-control bg-light" id="employee_type" name="employee_type" value="{{ $model->employee_type }}" readonly>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-2">
                                        <label class="form-label" for="bisnis_unit">Bisnis Unit</label>
                                        <input type="text" class="form-control bg-light" id="bisnis_unit" name="bisnis_unit" value="{{ $model->bisnis_unit }}" readonly>
                                    </div>
                                </div>
                            </div>
                            <div class="row my-2">
                                <div class="col-md-6">
                                    <div class="mb-2">
                                        <label class="form-label" for="company_filter">Filter Company:</label>
                                            <input type="text" class="form-control bg-light" id="company_filter" name="company_filter" value="{{ $model->company_filter }}" readonly>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="mb-2">
                                        <label class="form-label" for="location_filter">Filter Locations:</label>
                                            <input type="text" class="form-control bg-light" id="location_filter" name="location_filter" value="{{ $model->location_filter }}" readonly>
                                    </div>
                                </div>
                            </div>
                            
                            @if($schedulemasterpa)
                            <div class="row my-2">
                                <div class="col-md-5">
                                    <div class="form-group">
                                        <div class="form-check">
                                            <input type="checkbox" class="form-check-input" id="review_360" name="review_360" value="1" @if ($model->review_360 == 1) checked @endif>
                                            <label class="form-check-label fw-semibold" for="review_360">Ignore 360 Review</label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            @endif
                        </div>
                        <div class="row my-2">
                            <div class="col-md-6">
                                <div class="mb-2">
                                    <label class="form-label" for="start_join_date">Start Join Date</label>
                                    <input type="date" name="start_join_date" id="start_join_date" class="form-control" value="{{ $model->start_join_date }}" onclick="toggleMaster()" placeholder="mm/dd/yyyy">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-2">
                                    <label class="form-label" for="last_join_date">Last Join Date</label>
                                    <input type="date" name="last_join_date" id="last_join_date" class="form-control" value="{{ $model->last_join_date }}" onclick="toggleMaster()" placeholder="mm/dd/yyyy">
                                </div>
                            </div>
                            <div class="col-12">
                                <div id="joinDateError" class="text-danger small" @if(!$errors->has('start_join_date') && !$errors->has('last_join_date')) style="display:none" @endif>{{ $errors->first('start_join_date') ?: $errors->first('last_join_date') ?: 'Start Join Date or Last Join Date must be filled in.' }}</div>
                            </div>
                        </div>
                        <div class="row my-2">
                            <div class="col-md-6">
                                <div class="mb-2">
                                    <label class="form-label" for="start">Start Date</label>
                                    <input type="date" name="start_date" class="form-control" id="start" value="{{ $model->start_date }}" placeholder="mm/dd/yyyy" onclick="toggleMaster()">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-2">
                                    <label class="form-label" for="end">End Date</label>
                                    <input type="date" name="end_date" class="form-control" id="end" value="{{ $model->end_date }}" placeholder="mm/dd/yyyy" onclick="toggleMaster()">
                                </div>
                            </div>
                        </div>
                        <div id="nonmaster2" @if($hidediv=='1') style="display:none" @endif>
                            <div class="row my-2">
                                <div class="col-md-5">
                                    <div class="mb-2">
                                        <div class="form-check">
                                            <input type="checkbox" class="form-check-input" id="checkbox_reminder" name="checkbox_reminder" value="1" @if ($model->checkbox_reminder == 1) checked @endif>
                                            <label class="form-check-label fw-semibold" for="checkbox_reminder">Reminder</label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="reminders" @if ($model->checkbox_reminder == 0) hidden @endif>
                                <div class="row my-2">
                                    <div class="col-md-4">
                                        <div class="mb-2">
                                            <label class="form-label" for="inputState">Reminder By</label>
                                            <select id="inputState" name="inputState" class="form-select" onchange="toggleDivs()">
                                                <option value="repeaton" @if ($model->inputState == 'repeaton') selected @endif>Repeat On</option>
                                                <option value="beforeenddate" @if ($model->inputState == 'beforeenddate') selected @endif>Before End Date</option>
                                            </select>
                                        </div>
                                    </div>
                                </div>
                                <div id="repeaton" style="display: @if ($model->inputState == 'beforeenddate') none @endif">
                                    <div class="row">
                                        <div class="col-12 col-md-auto">
                                            @php $repeat_days = $repeat_days = explode(',', $model->repeat_days); @endphp
                                            <div class="btn-group mb-2 d-block d-md-flex" role="group" aria-label="Vertical button group">
                                                <button type="button" name="repeat_days[]" value="Mon" class="btn btn-outline-primary btn-sm day-button {{ in_array('Mon', $repeat_days) ? 'active' : '' }}">Mon</button>
                                                <button type="button" name="repeat_days[]" value="Tue" class="btn btn-outline-primary btn-sm day-button {{ in_array('Tue', $repeat_days) ? 'active' : '' }}">Tue</button>
                                                <button type="button" name="repeat_days[]" value="Wed" class="btn btn-outline-primary btn-sm day-button {{ in_array('Wed', $repeat_days) ? 'active' : '' }}">Wed</button>
                                                <button type="button" name="repeat_days[]" value="Thu" class="btn btn-outline-primary btn-sm day-button {{ in_array('Thu', $repeat_days) ? 'active' : '' }}">Thu</button>
                                                <button type="button" name="repeat_days[]" value="Fri" class="btn btn-outline-primary btn-sm day-button {{ in_array('Fri', $repeat_days) ? 'active' : '' }}">Fri</button>
                                                <button type="button" name="repeat_days[]" value="Sat" class="btn btn-outline-primary btn-sm day-button {{ in_array('Sat', $repeat_days) ? 'active' : '' }}">Sat</button>
                                                <button type="button" name="repeat_days[]" value="Sun" class="btn btn-outline-primary btn-sm day-button {{ in_array('Sun', $repeat_days) ? 'active' : '' }}">Sun</button>
                                            </div>
                                        </div>
                                        <div class="col-md-auto text-end">
                                            <button type="button" class="btn btn-outline-primary btn-sm mb-2" id="select-all">Select All</button>
                                        </div>
                                    </div>
                                </div>
                                <div class="row" id="beforeenddate" style="display: @if ($model->inputState == 'repeaton' || $model->checkbox_reminder == 0) none @endif">
                                    <div class="col-md-4">
                                        <div class="input-group mb-3">
                                            <input type="text" class="form-control" name="before_end_date" oninput="validateInput(this)" value="{{ $model->before_end_date }}">
                                            <div class="input-group-append">
                                                <span class="input-group-text">Days</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="row my-3">
                                    <div class="col-12">
                                        <div class="mb-2">
                                            <label class="form-label" for="messages">Messages</label>
                                            {{-- Quill di resources/js/schedule.js membaca isi awal editor dari HTML di dalam container ini --}}
                                            <div class="message-editor">
                                                <div id="editor-container">{!! $model->messages !!}</div>
                                            </div>
                                            <textarea name="messages" id="messages" class="d-none">{{ $model->messages }}</textarea>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end gap-2 border-top pt-3 mt-3">
                            <input type="hidden" name="repeat_days_selected" id="repeatDaysSelected">
                            <a href="{{ route('schedules') }}" class="btn btn-outline-secondary px-4">Cancel</a>
                            <button type="submit" class="btn btn-primary px-4">Submit</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
<!-- Tambahkan script JavaScript untuk mengumpulkan nilai repeat_days[] -->
@push('scripts')
<script>
    // Schedule PA / Goals wajib isi minimal satu join date.
    document.getElementById('scheduleForm').addEventListener('submit', function(e) {
        var type = document.getElementById('event_type_s').value;
        var startJoin = document.getElementById('start_join_date').value;
        var lastJoin = document.getElementById('last_join_date').value;
        var errorBox = document.getElementById('joinDateError');

        if ((type === 'schedulepa' || type === 'goals') && !startJoin && !lastJoin) {
            e.preventDefault();
            e.stopImmediatePropagation();
            errorBox.style.display = 'block';
            errorBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return;
        }
        errorBox.style.display = 'none';
    });
</script>
<script>
    document.getElementById('scheduleForm').addEventListener('submit', function() {
        var repeatDaysButtons = document.getElementsByName('repeat_days[]');
        var repeatDaysSelected = [];
        repeatDaysButtons.forEach(function(button) {
            if (button.classList.contains('active')) {
                repeatDaysSelected.push(button.value);
            }
        });
        document.getElementById('repeatDaysSelected').value = repeatDaysSelected.join(',');
    });
    function toggleDivs() {
        var selectBox = document.getElementById("inputState");
        var repeatOnDiv = document.getElementById("repeaton");
        var beforeEndDateDiv = document.getElementById("beforeenddate");
        
        if (selectBox.value === "repeaton") {
            repeatOnDiv.style.display = "block";
            beforeEndDateDiv.style.display = "none";
        } else {
            repeatOnDiv.style.display = "none";
            beforeEndDateDiv.style.display = "block";
        }
    }
    function toggleMaster() {
        
        var event_type = document.getElementById("event_type_s");
        const startInput = document.getElementById('start');
        const endInput = document.getElementById('end');
        const startJoinInput = document.getElementById('start_join_date');
        const endJoinInput = document.getElementById('last_join_date');
        
        // console.log(startInput);
        if (event_type.value === 'schedulepa') {
            // Set min and max from the server-rendered values
            const startDate = "{{ optional($schedulemasterpa)->start_date ? \Carbon\Carbon::parse(optional($schedulemasterpa)->start_date)->format('Y-m-d') : '' }}";
            const endDate = "{{ optional($schedulemasterpa)->end_date ? \Carbon\Carbon::parse(optional($schedulemasterpa)->end_date)->format('Y-m-d') : '' }}";
            startInput.min = startDate;
            startInput.max = endDate;
            endInput.min = startDate;
            endInput.max = endDate;

            const startJoinDateFromDB = "{{ optional($schedulemasterpa)->start_join_date ? \Carbon\Carbon::parse(optional($schedulemasterpa)->start_join_date)->format('Y-m-d') : '' }}";
            const lastJoinDateFromDB = "{{ optional($schedulemasterpa)->last_join_date ? \Carbon\Carbon::parse(optional($schedulemasterpa)->last_join_date)->format('Y-m-d') : '' }}";

            if (startJoinDateFromDB) {
                startJoinInput.min = startJoinDateFromDB;
                endJoinInput.min = startJoinDateFromDB;
                startJoinInput.setAttribute("required", true);
            }

            if (lastJoinDateFromDB) {
                startJoinInput.max = lastJoinDateFromDB;
                endJoinInput.max = lastJoinDateFromDB;
                endJoinInput.setAttribute("required", true);
            }
        } else if (event_type.value === 'goals') {
            // Set min and max from the server-rendered values
            const startDate = "{{ optional($schedulemastergoals)->start_date ? \Carbon\Carbon::parse(optional($schedulemastergoals)->start_date)->format('Y-m-d') : '' }}";
            const endDate = "{{ optional($schedulemastergoals)->end_date ? \Carbon\Carbon::parse(optional($schedulemastergoals)->end_date)->format('Y-m-d') : '' }}";
            startInput.min = startDate;
            startInput.max = endDate;
            endInput.min = startDate;
            endInput.max = endDate;

            const startJoinDateFromDB = "{{ optional($schedulemastergoals)->start_join_date ? \Carbon\Carbon::parse(optional($schedulemastergoals)->start_join_date)->format('Y-m-d') : '' }}";
            const lastJoinDateFromDB = "{{ optional($schedulemastergoals)->last_join_date ? \Carbon\Carbon::parse(optional($schedulemastergoals)->last_join_date)->format('Y-m-d') : '' }}";

            if (startJoinDateFromDB) {
                startJoinInput.min = startJoinDateFromDB;
                endJoinInput.min = startJoinDateFromDB;
                startJoinInput.setAttribute("required", true);
            }

            if (lastJoinDateFromDB) {
                startJoinInput.max = lastJoinDateFromDB;
                endJoinInput.max = lastJoinDateFromDB;
                endJoinInput.setAttribute("required", true);
            }
        }else {
            // Clear min and max if event_type is not 'schedulepa'
            startInput.min = '';
            startInput.max = '';
            endInput.min = '';
            endInput.max = '';
            startJoinInput.removeAttribute("required");
            endJoinInput.removeAttribute("required");
        }
    }

    function validateInput(input) {
        //input.value = input.value.replace(/[^0-9,]/g, '');
        input.value = input.value.replace(/[^0-9]/g, '');
    }
</script>
@endpush