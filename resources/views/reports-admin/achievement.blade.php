<div class="row">
    <div class="col-md-12">
      <div class="card shadow mb-4">
        <div class="card-header">
            <div class="row">
              <div class="col-md-auto text-center">
                  @foreach ([
                      'all' => __('All Task'),
                      'Draft' => 'Draft',
                      'Rejected' => __('Waiting For Revision'),
                      'Pending' => __('Pending'),
                      'Approved' => __('Approved'),
                      'via_pa' => __('Filled in PA Only'),
                      'not_filled' => __('Achievement Not Filled'),
                      'no_goal' => __('No Goal Yet'),
                  ] as $statusKey => $statusLabel)
                  <button class="btn btn-outline-primary btn-sm px-2 my-1 me-1 achievement-status-btn {{ $statusKey === 'all' ? 'active' : '' }}" data-status="{{ $statusKey }}" title="{{ \App\Services\AchievementReportService::statusHint($statusKey) }}">{{ $statusLabel }}</button>
                  @endforeach
              </div>
            </div>
          </div>
        <div class="card-body">
            <table class="table table-sm table-hover nowrap align-middle w-100" id="adminAchievementTable" data-url="{{ route('admin.reports.achievement-data') }}" data-filters="{{ json_encode($filters) }}" cellspacing="0">
                <thead class="thead-light">
                    <tr>
                        <th>Employees</th>
                        <th>Details</th>
                        <th>Status</th>
                        <th>Period</th>
                        <th>Initiated On</th>
                        <th>{{ __('Last Updated On') }}</th>
                    </tr>
                </thead>
                <tbody>
                </tbody>
            </table>
        </div>
      </div>
    </div>
</div>

{{-- Modal detail Achievement — SATU shell, isinya dimuat lewat AJAX. --}}
<div class="modal fade" id="modalAchievementDetail" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg" id="achievementDetailContent">
            <div class="modal-header bg-light border-bottom">
                <h5 class="modal-title fw-bold">{{ __('Achievement') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="p-5 text-center text-muted">
                    <div class="spinner-border spinner-border-sm me-2" role="status"></div>{{ __('Loading') }}...
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    // Blok ini di-inject lewat AJAX dan dieksekusi ulang setiap kali
    // konten dimuat ulang. Tanpa penjaga ini, handler click menumpuk
    // dan satu klik akan memicu beberapa request sekaligus.
    if (!window.kpnAchievementDetailBound) {
        window.kpnAchievementDetailBound = true;

        // Isi modal dimuat saat dibuka, bukan di-render untuk semua baris.
        document.addEventListener('click', function (e) {
            const button = e.target.closest('.btn-achievement-detail');
            if (!button) {
                return;
            }

            e.preventDefault();

            const content = document.getElementById('achievementDetailContent');
            const placeholder = '<div class="modal-header bg-light border-bottom">'
                + '<h5 class="modal-title fw-bold">{{ __('Achievement') }}</h5>'
                + '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
                + '<div class="modal-body"><div class="p-5 text-center text-muted">'
                + '<div class="spinner-border spinner-border-sm me-2" role="status"></div>{{ __('Loading') }}...</div></div>';

            content.innerHTML = placeholder;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('modalAchievementDetail')).show();

            fetch(button.dataset.detailUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (response) {
                    if (!response.ok) {
                        throw new Error(response.status);
                    }
                    return response.text();
                })
                .then(function (html) {
                    content.innerHTML = html;
                    initMiniProgress(content);
                })
                .catch(function () {
                    content.innerHTML = placeholder.replace(/<div class="p-5[\s\S]*?<\/div>\s*<\/div>/,
                        '<div class="p-5 text-center text-muted">{{ __('Failed to load achievement details.') }}</div></div>');
                });
        });
    }
</script>
