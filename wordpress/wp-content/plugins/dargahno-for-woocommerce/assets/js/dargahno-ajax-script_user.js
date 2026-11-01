jQuery(document).ready(function($){
                     $.ajax({
                        type: 'POST',
                        url: dargahno_ajax_object_user.ajax_url,
                        data: {
                            action: 'nonce_crated',
                            nonce: dargahno_ajax_object_user._nonce,
                        },
                        success: function(response) {}
                   });
});