</div>
    </div>
</div>

<!-- Toast Container -->
<div class="toast-container position-fixed bottom-0 end-0 p-3">
    <div id="liveToast" class="toast" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="toast-header">
            <strong class="me-auto">Notification</strong>
            <button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
        <div class="toast-body">
            <!-- Message will be inserted here -->
        </div>
    </div>
</div>

<script>
// --- Global Toast Function ---
function showToast(message, type = 'success') {
    const toastLiveExample = document.getElementById('liveToast');
    const toastBody = toastLiveExample.querySelector('.toast-body');
    
    // Reset classes
    toastLiveExample.classList.remove('text-bg-success', 'text-bg-danger');

    if (type === 'success') {
        toastLiveExample.classList.add('text-bg-success');
    } else if (type === 'error') {
        toastLiveExample.classList.add('text-bg-danger');
    }

    toastBody.textContent = message;
    
    const toast = new bootstrap.Toast(toastLiveExample);
    toast.show();
}

// --- Global API Client for Browser-side JS ---
const API_KEY = '<?php echo defined("UI_API_KEY") ? UI_API_KEY : ""; ?>';
const API_BASE_URL = '<?php echo rtrim(API_BASE_URL, "/"); ?>';

async function api_request(endpoint, method = 'GET', data = null) {
    const url = API_BASE_URL + endpoint;
    const headers = {
        'Content-Type': 'application/json',
        'X-Api-Key': API_KEY
    };
    if (window.PACHIN_AUTH_CONTEXT) {
        if (window.PACHIN_AUTH_CONTEXT.sessionToken) {
            headers['X-User-Session-Token'] = window.PACHIN_AUTH_CONTEXT.sessionToken;
        }
        if (window.PACHIN_AUTH_CONTEXT.isTrueSuperAdmin && window.PACHIN_AUTH_CONTEXT.previewRoleId) {
            headers['X-Preview-Role-Id'] = String(window.PACHIN_AUTH_CONTEXT.previewRoleId);
        }
    }

    const config = {
        method: method,
        headers: headers
    };

    if (data && (method === 'POST' || method === 'PUT')) {
        config.body = JSON.stringify(data);
    }
    
    const response = await fetch(url, config);

    const text = await response.text();
    let responseData;
    try {
        responseData = JSON.parse(text);
    } catch(e) {
        // Handle cases where response is not JSON
        throw new Error(text || 'Invalid JSON response from server.');
    }

    if (!response.ok) {
        throw new Error(responseData.message || responseData.error || 'An unknown API error occurred.');
    }

    return responseData;
}

function api_post_js(endpoint, data) {
    return api_request(endpoint, 'POST', data);
}

function api_get_js(endpoint) {
    return api_request(endpoint, 'GET');
}

</script>
<?php if (($_SESSION['actual_user_role'] ?? ($_SESSION['user_role'] ?? '')) === 'admin'): ?>
<script src="assets/js/rbac_gear.js?v=<?= @filemtime(__DIR__ . '/../assets/js/rbac_gear.js') ?: 1; ?>"></script>
<?php endif; ?>
</body>
</html>