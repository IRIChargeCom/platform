jQuery(document).ready(function($) {
    var page = 1;

    function loadReports(pageNumber) {
        $('#dargahno-reports-content').append('<div class="report-loading" style="position: absolute; width: 100%; height: 100%; z-index: 9999; background: #000; opacity: 0.6; top: 0; right: 0"></div>');
        $.ajax({
            type: 'POST',
            url: dargahno_ajax_object.ajax_url,
            data: {
                action: 'load_dargahno_reports',
                page: pageNumber,
            },
            success: function(response) {
                $('#dargahno-reports-content').html(response);
                $('.report-loading').remove();
            },
        });
    }

    // Initial load
    //loadReports(page);

    // Handle page number clicks
    $('#dargahno-reports-content').on('click', '.pagination-link', function(e) {
        e.preventDefault();
        page = $(this).data('page');
        loadReports(page);
    });
});
