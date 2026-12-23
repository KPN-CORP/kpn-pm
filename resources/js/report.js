import $ from 'jquery';

function hideLoader() {
    $("#preloader").hide();
}

import bootstrap from "bootstrap/dist/js/bootstrap.bundle.min.js";
import { initializePopovers } from "./popovers";

// Report Achievement: semua karyawan (ribuan baris), jadi dimuat per halaman
// dari server. Mengembalikan false kalau report yang tampil bukan Achievement.
function initAchievementTable() {
    const customsearch = $("#customsearch");
    let searchTimer = null;

    // Lepas handler dari tabel sebelumnya (report diganti / filter di-apply)
    customsearch.off(".achievement");

    const table = document.getElementById("adminAchievementTable");
    if (!table) {
        return false;
    }

    let status = "all";

    const dataTable = $(table).DataTable({
        serverSide: true,
        processing: true,
        ajax: {
            url: table.dataset.url,
            type: "POST",
            headers: { "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr("content") },
            data: function (params) {
                const filters = JSON.parse(table.dataset.filters);
                params.filterYear = filters.period;
                params.group_company = filters.group_company;
                params.location = filters.location;
                params.company = filters.company;
                params.status = status;
            },
        },
        columnDefs: [
            { targets: [1, 3], orderable: false },
            { targets: [1, 2, 4, 5], className: "text-center" },
        ],
        order: [[0, "asc"]],
        search: { search: customsearch.val() || "" },
        dom: "lrtip",
        lengthMenu: [10, 25, 50, 100],
        pageLength: 50,
        scrollCollapse: true,
        scrollX: true,
    });

    customsearch.on("input.achievement", function () {
        const value = this.value;
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            dataTable.search(value).draw();
        }, 400);
    });

    $(".achievement-status-btn").on("click", function () {
        $(".achievement-status-btn").removeClass("active");
        $(this).addClass("active");
        status = $(this).data("status");
        dataTable.draw();
    });

    return true;
}

function adminReportType(val) {
    $("#report_type").val(val);
    const reportForm = $("#admin_report_filter");
    const exportButton = $("#export");
    const reportContentDiv = $("#report_content");
    const customsearch = $("#customsearch");
    const formData = reportForm.serialize();

    // initializePopovers() dulu dipanggil di sini — sebelum AJAX — sehingga
    // memasang popover pada konten report SEBELUMNYA yang sebentar lagi
    // dibuang. Sekarang popover memakai delegasi di <body>, jadi tidak perlu
    // dipasang ulang sama sekali.
    showLoader();
    if (val) {
        exportButton.removeClass("disabled"); // Enable export button
    } else {
        exportButton.addClass("disabled"); // Enable export button
    }
    $.ajax({
        url: "/admin/get-report-content", // Endpoint URL to fetch report content
        method: "POST",
        data: formData, // Send serialized form data
        success: function (data) {

            reportContentDiv.html(data);

            // init progress bar setelah html masuk
            initMiniProgress(
                document.getElementById(
                    'report_content'
                )
            );

            if (initAchievementTable()) {
                hideLoader();
                return;
            }

            const reportGoalsTable = $("#adminReportTable").DataTable({
                dom: "lrtip",
                stateSave: true,
                pageLength: 50,
                scrollCollapse: true,
                scrollX: true
            });

            // Retrieve previous search value from stateSave
            let savedState = reportGoalsTable.state.loaded();

            if (
                savedState &&
                savedState.search.search
            ) {
                reportGoalsTable
                    .search(savedState.search.search)
                    .draw();

                customsearch.val(
                    savedState.search.search
                );
            }

            reportGoalsTable.on(
                'draw',
                function () {

                    initializePopovers();

                    // redraw datatable
                    initMiniProgress(
                        document.getElementById(
                            'report_content'
                        )
                    );
                }
            );

            customsearch.keyup(function () {
                reportGoalsTable
                    .search($(this).val())
                    .draw();
            });

            $(".filter-btn").on(
                "click",
                function () {

                    const filterValue =
                        $(this).data("id");

                    if (
                        filterValue === "all"
                    ) {

                        reportGoalsTable
                            .search("")
                            .draw();

                    } else {

                        reportGoalsTable
                            .search(filterValue)
                            .draw();
                    }
                }
            );

            initializePopovers();

            hideLoader();
        },
        error: function (xhr, status, error) {
            console.error("Error fetching report content:", error);
            // Optionally display an error message to the user
            reportContentDiv.html("");
        },
    });
    return; // Prevent default form submission
}

window.adminReportType = adminReportType;

document.addEventListener("DOMContentLoaded", function () {
    const reportForm = $("#admin_report_filter");
    const exportButton = $("#export");
    const reportContentDiv = $("#report_content");
    const customsearch = $("#customsearch");

    // Submit form event handler
    reportForm.on("submit", function (event) {
        event.preventDefault(); // Prevent default form submission behavior
        const formData = reportForm.serialize(); // Serialize form data
        showLoader();

        // Send AJAX request to fetch and display report content
        $.ajax({
            url: "/admin/get-report-content", // Endpoint URL to fetch report content
            method: "POST",
            data: formData, // Send serialized form data
            success: function (data) {
                reportContentDiv.html(data); // Update report content
                exportButton.removeClass("disabled"); // Enable export button

                if (initAchievementTable()) {
                    hideLoader();
                    $("#offcanvas-cancel").click();
                    return;
                }

                const reportGoalsTable = $("#adminReportTable").DataTable({
                    dom: "lrtip",
                    stateSave: true,
                    pageLength: 50,
                    scrollCollapse: true,
                    scrollX: true
                });

                // Retrieve previous search value from stateSave
                let savedState = reportGoalsTable.state.loaded();  
                if (savedState && savedState.search.search) {
                    reportGoalsTable.search(savedState.search.search).draw();
                    customsearch.val(savedState.search.search); // Set input value
                }
                
                customsearch.on("keyup", function () {
                    reportGoalsTable.search($(this).val()).draw();
                });

                $(".filter-btn").on("click", function () {
                    const filterValue = $(this).data("id");

                    if (filterValue === "all") {
                        reportGoalsTable.search("").draw(); // Clear the search for 'All Task'
                    } else {
                        reportGoalsTable.search(filterValue).draw();
                    }
                });

                initializePopovers();

                hideLoader();

                $("#offcanvas-cancel").click();
            },
            error: function (xhr, status, error) {
                console.error("Error fetching report content:", error);
                // Optionally display an error message to the user
                reportContentDiv.html(
                    "Error fetching report content. Please try again."
                );
            },
        });
    });

    // Optional: Add event listener for exportButton if needed
    exportButton.on("click", function () {
        const reportContent = reportContentDiv.html();
        // Code here to handle exporting the report content
    });
});


function reportType(val) {
    $("#report_type").val(val);
    const reportForm = $("#report_filter");
    const exportButton = $("#export");
    const reportContentDiv = $("#report_content");
    const customsearch = $("#customsearch");
    const formData = reportForm.serialize();
    
    showLoader();
    if (val) {
        exportButton.removeClass("disabled"); // Enable export button
    } else {
        exportButton.addClass("disabled"); // Disable export button
    }

    $.ajax({
        url: "/get-report-content", // Endpoint URL to fetch report content
        method: "POST",
        data: formData, // Send serialized form data
        success: function (data) {
            reportContentDiv.html(data); // Update report content

            const reportGoalsTable = $("#reportGoalsTable").DataTable({
                dom: "lrtip",
                stateSave: true,
                pageLength: 50,
                scrollCollapse: true,
                scrollX: true
            });

            // Reinitialize popovers after the table is drawn
            reportGoalsTable.on('draw', function () {
                initializePopovers();
            });

            // Initialize popovers for the newly loaded content
            initializePopovers();

            customsearch.keyup(function () {
                reportGoalsTable.search($(this).val()).draw();
            });

            $(".filter-btn").on("click", function () {
                const filterValue = $(this).data("id");

                if (filterValue === "all") {
                    reportGoalsTable.search("").draw(); // Clear the search for 'All Task'
                } else {
                    reportGoalsTable.search(filterValue).draw();
                }
            });

            hideLoader();
        },
        error: function (xhr, status, error) {
            console.error("Error fetching report content:", error);
            // Optionally display an error message to the user
            reportContentDiv.html("");
            hideLoader();
        },
    });

    return; // Prevent default form submission
}

window.reportType = reportType;

document.addEventListener("DOMContentLoaded", function () {
    const reportForm = $("#report_filter");
    const exportButton = $("#export");
    const reportContentDiv = $("#report_content");
    const customsearch = $("#customsearch");

    // Submit form event handler
    reportForm.on("submit", function (event) {
        event.preventDefault(); // Prevent default form submission behavior

        const formData = reportForm.serialize(); // Serialize form data

        showLoader();

        // Send AJAX request to fetch and display report content
        $.ajax({
            url: "/get-report-content", // Endpoint URL to fetch report content
            method: "POST", // Use POST method
            data: formData, // Send serialized form data
            success: function (data) {
                reportContentDiv.html(data); // Update report content with the returned HTML
                exportButton.removeClass("disabled"); // Enable export button

                const reportGoalsTable = $("#reportGoalsTable").DataTable({
                    dom: "lrtip",
                    stateSave: true,
                    pageLength: 50,
                    scrollCollapse: true,
                    scrollX: true
                });
                customsearch.on("keyup", function () {
                    reportGoalsTable.search($(this).val()).draw();
                });

                $(".filter-btn").on("click", function () {
                    const filterValue = $(this).data("id");

                    if (filterValue === "all") {
                        reportGoalsTable.search("").draw(); // Clear the search for 'All Task'
                    } else {
                        reportGoalsTable.search(filterValue).draw();
                    }
                });
                initializePopovers();
                hideLoader();

                $("#offcanvas-cancel").click();
            },
            error: function (xhr, status, error) {
                console.error("Error fetching report content:", error);
                // Optionally display an error message to the user
                reportContentDiv.html(
                    "Error fetching report content. Please try again."
                );
            },
        });
    });

    // Optional: Add event listener for exportButton if needed
    exportButton.on("click", function () {
        const reportContent = reportContentDiv.html();
        // Code here to handle exporting the report content
    });
});

function exportExcel() {
    const reportType = $("#reportType").val(); // Pastikan ID sesuai dengan select di blade
    const exportBtn = $("#exportBtn");

    // ðŸ”¥ KHUSUS ACHIEVEMENT: Pakai AJAX + SweetAlert Progress
    if (reportType === 'Achievement') {
        
        // Tampilkan SweetAlert Loading
        Swal.fire({
            title: 'Menyiapkan Achievement...',
            html: 'Mohon tunggu, file sedang diproses...<br><br>' +
                  '<div class="progress" style="height: 20px;">' +
                  '<div id="swal-progress" class="progress-bar progress-bar-striped progress-bar-animated bg-danger" style="width: 0%"></div>' +
                  '</div>',
            allowOutsideClick: false,
            didOpen: () => {
                Swal.showLoading();
                // Animasi progress bar manual
                let progress = 0;
                let timer = setInterval(() => {
                    progress += 10;
                    $('#swal-progress').css('width', progress + '%');
                    if (progress >= 90) clearInterval(timer);
                }, 300);
            }
        });

        $.ajax({
            url: "/admin-export", // Pastikan route ini mengarah ke controller yang benar
            type: "POST",
            headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
            data: {
                export_report_type: 'Achievement',
                export_group_company: ($("#group_company").val() || []).join(','),
                export_company: ($("#company").val() || []).join(','),
                export_location: ($("#location").val() || []).join(','),
                export_period: $("#filterYear").val(),
            },
            success: function(res) {
                $('#swal-progress').css('width', '100%');
                Swal.close();
                // Langsung download
                window.location.href = '/storage/' + res.file;
            },
            error: function() {
                Swal.fire('Gagal!', 'Export error', 'error');
            }
        });

    } else {
        // ðŸ”¥ FITUR LAIN: Pakai submit form standar (biar nggak rusak/error 404)
        if(!reportType) {
            alert('Silakan pilih report terlebih dahulu!');
            return;
        }

        console.log('ðŸ“¥ Trigger Normal Export untuk:', reportType);
        
        $("#export_report_type").val(reportType);
        $("#export_group_company").val(($("#group_company").val() || []).join(','));
        $("#export_company").val(($("#company").val() || []).join(','));
        $("#export_location").val(($("#location").val() || []).join(','));
        $("#export_period").val($("#filterYear").val());

        $("#exportForm").submit();
    }
}

window.exportExcel = exportExcel;

function checkFile(filePath) {

    let interval = setInterval(() => {

        $.get('/check-file', { file: filePath }, function(res) {

            if (res.exists) {

                clearInterval(interval);

                window.location.href = '/storage/' + filePath;

            }

        });

    }, 5000);
}

function handleDeleteEmployeePA(element) {
    var id = element.getAttribute('data-id');

    Swal.fire({
        title: 'Are you sure?',
        text: "This Employee will be terminated!",
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: "#AB2F2B",
        
        confirmButtonText: 'Yes, delete it!',
        reverseButtons: true,
    }).then((result) => {
        if (result.isConfirmed) {
            // If confirmed, make AJAX DELETE request using Fetch
            fetch('/admemployeedestroy', {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
                },
                body: JSON.stringify({ id: id })
            })
            .then(response => response.json())
            .then(data => {
                // Success: Show success message
                if (data.success) {
                    Swal.fire(
                        'Deleted!',
                        'The employee has been terminated.',
                        'success'
                    );
                    // Optionally, remove the deleted employee from the DOM (e.g., remove the row from a table)
                    element.closest('tr').remove();
                }
            })
            .catch(error => {
                // Error: Show error message
                Swal.fire(
                    'Error!',
                    'There was a problem deleting the employee.',
                    'error'
                );
            });
        }
    });
}

// Make the function accessible globally
window.handleDeleteEmployeePA = handleDeleteEmployeePA;



