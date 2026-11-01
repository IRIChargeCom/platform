function testAPI(action) {
    const resultDiv = document.getElementById('result-' + action);
    const logDiv = document.getElementById('full-log');
    
    resultDiv.innerHTML = '<div class="loading">⏳ در حال پردازش...</div>';
    
    let data = {
        action: 'snv_test_api',
        nonce: snvAjax.nonce,
        test_action: action
    };
    
    if (action === 'update_product') {
        data.price = document.getElementById('new_price').value;
        data.stock = document.getElementById('new_stock').value;
    }
    
    jQuery.post(snvAjax.ajax_url, data, function(response) {
        let html = '';
        
        if (response.success) {
            html = '<div class="success">✅ موفق</div>';
            html += '<pre>' + JSON.stringify(response.data, null, 2) + '</pre>';
        } else {
            html = '<div class="error">❌ خطا</div>';
            html += '<pre>' + JSON.stringify(response.data, null, 2) + '</pre>';
        }
        
        resultDiv.innerHTML = html;
        logDiv.innerHTML = '<pre>' + response.log + '</pre>';
    });
}
