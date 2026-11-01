<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

// --- CONFIGURATION ---
// This script assumes it is in the `my_api` directory, at the same level as `central_api`.
// Please adjust the API_BASE_URL if your setup is different.
define('API_BASE_URL', 'https://1dafe.ir/central_api/api'); 
define('API_KEY', 'P@ch!n_U!_S3cr3t_K$y_2024'); // The API key for the UI

/**
 * A simple helper function to call the API using cURL.
 * @param string $method The HTTP method (e.g., 'POST', 'GET').
 * @param string $endpoint The API endpoint (e.g., '/brands.php').
 * @param mixed|null $data The data to send (will be JSON-encoded for POST/PUT, or query string for GET). If GET, data is appended to URL.
 * @return array The decoded API response.
 */
function call_api($method, $endpoint, $data = null) {
    $url = rtrim(API_BASE_URL, '/') . '/' . ltrim($endpoint, '/');
    $curl = curl_init();

    if ($method === 'GET' && $data) {
        $url .= '?' . http_build_query($data);
    }

    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method); // Set custom request for all methods

    if ($method === 'POST' || $method === 'PUT') {
        if ($data) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($data));
        }
    }
    
    curl_setopt($curl, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-Api-Key: ' . API_KEY
    ]);
    // On some hosts or local setups, you might need to disable SSL verification.
    // curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
    // curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);

    $response_body = curl_exec($curl);
    $status_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);

    if (curl_errno($curl)) {
        $error_msg = curl_error($curl);
        curl_close($curl);
        return ['status_code' => 0, 'body' => null, 'error' => 'Curl Error: ' . $error_msg];
    }

    curl_close($curl);
    $decoded_body = json_decode($response_body, true);
    return ['status_code' => $status_code, 'body' => $decoded_body];
}

/**
 * Reads a JSON file and returns its content as a PHP array.
 * @param string $filePath The path to the JSON file.
 * @return array The decoded data or an empty array on error.
 */
function read_json_file($filePath) {
    if (!file_exists($filePath)) {
        echo "<p class='status error'>Error: File not found at '{$filePath}'</p>";
        return [];
    }
    $json_content = file_get_contents($filePath);
    $decoded = json_decode($json_content, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        echo "<p class='status error'>Error decoding JSON from '{$filePath}': " . json_last_error_msg() . "</p>";
        return [];
    }
    return $decoded;
}

echo "<!DOCTYPE html><html lang='en'><head><meta charset='UTF-8'><title>Data Importer</title>";
echo "<style>body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif; line-height: 1.6; padding: 20px; } h1, h2 { border-bottom: 1px solid #eee; padding-bottom: 10px; } .status { padding: 10px; margin: 10px 0; border-radius: 5px; } .success { background-color: #e8f5e9; color: #2e7d32; } .error { background-color: #ffebee; color: #c62828; } pre { background-color: #f5f5f5; padding: 15px; border-radius: 5px; white-space: pre-wrap; word-wrap: break-word; } form { margin-bottom: 20px; padding: 15px; border: 1px solid #ddd; border-radius: 5px; background-color: #f9f9f9; } form label { display: block; margin-bottom: 5px; } form input[type='checkbox'] { margin-right: 5px; } form button { padding: 10px 20px; background-color: #007bff; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 16px; margin-top: 10px; } form button:hover { background-color: #0056b3; } .status.info { background-color: #e0f7fa; color: #00838f; }</style>";
echo "</head><body>";

echo "<h1>Data Import Tool</h1>";

// Display the form if not submitted or on GET request
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['submit_import'])) {
    echo "<form method='POST' action=''>";
    echo "<h2>Select items to import:</h2>";
    echo "<label><input type='checkbox' name='import_brands' value='1' checked> Brands (data/brands.json)</label>";
    echo "<label><input type='checkbox' name='import_colors' value='1' checked> Colors (data/colors.json)</label>";
    echo "<label><input type='checkbox' name='import_models' value='1' checked> Models (data/models.json)</label>";
    echo "<button type='submit' name='submit_import'>Start Import</button>";
    echo "</form>";
}


// Process the import if form is submitted
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_import'])) {
    echo "<h1>Starting Data Import...</h1>";

    $import_brands = isset($_POST['import_brands']);
    $import_colors = isset($_POST['import_colors']);
    $import_models = isset($_POST['import_models']);

    $brand_name_to_new_id_map = []; // Map original brand name to new DB ID
    $brands_data_from_json = []; // Declare outside if block for model import

    if ($import_brands) {
        // --- 1. Import Brands ---
        echo "<h2>1. Importing Brands...</h2>";
        $brands_data_from_json = read_json_file('data/brands.json');
        
        if (!empty($brands_data_from_json)) {
            $result = call_api('POST', 'brands.php', $brands_data_from_json);
            if ($result['status_code'] >= 200 && $result['status_code'] < 300) {
                echo "<div class='status success'>Brands imported successfully! (" . count($brands_data_from_json) . " items)</div>";
                // Build the map from brand name to new ID from the successful imports
                if (isset($result['body']) && is_array($result['body'])) {
                    foreach ($result['body'] as $imported_brand) {
                        if (isset($imported_brand['name']) && isset($imported_brand['id'])) {
                            $brand_name_to_new_id_map[$imported_brand['name']] = $imported_brand['id'];
                        }
                    }
                }
            }
        } else {
            echo "<div class='status error'>Error importing brands. Status: {$result['status_code']}. Message: " . ($result['body']['message'] ?? 'No specific message.') . "</div>";
            // Detailed error reporting for brands
            if (isset($result['body']['results']) && is_array($result['body']['results'])) {
                foreach ($result['body']['results'] as $index => $item_result) {
                    $original_brand_name = $brands_data_from_json[$index]['name'] ?? 'Unknown';
                    if (isset($item_result['error'])) {
                        echo "<div class='status error'>- Failed to import brand '{$original_brand_name}': " . htmlspecialchars($item_result['error']) . "</div>";
                    } else {
                        // If successfully created (status 201 per item) or already exists.
                        // We need to fetch all current brands to build the map correctly in case of partial success or 'already exists'.
                        echo "<div class='status success'>- Brand '{$original_brand_name}' already exists or imported successfully.</div>";
                    }
                }
            } else {
                echo "<pre>" . htmlspecialchars(print_r($result['body'], true)) . "</pre>";
            }
        }
    } else {
        echo "<div class='status info'>Skipping Brand Import.</div>";
    }

    // Ensure brand_name_to_new_id_map is fully populated for model import, regardless of import_brands checkbox. 
    // This is crucial for models to link correctly to existing brands.
    // Fetch all current brands from the API.
    $all_current_brands_api_result = call_api('GET', 'brands.php');
    if ($all_current_brands_api_result['status_code'] >= 200 && $all_current_brands_api_result['status_code'] < 300 && isset($all_current_brands_api_result['body'])) {
        foreach ($all_current_brands_api_result['body'] as $b) {
            $brand_name_to_new_id_map[$b['name']] = $b['id'];
        }
    } else {
         echo "<div class='status error'>Could not fetch existing brands for model mapping. Model import may fail.</div>";
    }


    if ($import_colors) {
        // --- 2. Import Colors ---
        echo "<h2>2. Importing Colors...</h2>";
        $colors_data = read_json_file('data/colors.json');
        if (!empty($colors_data)) {
            $result = call_api('POST', 'colors.php', $colors_data);
            if ($result['status_code'] >= 200 && $result['status_code'] < 300) {
                echo "<div class='status success'>Colors imported successfully! (" . count($colors_data) . " items)</div>";
            } else {
                echo "<div class='status error'>Error importing colors. Status: {$result['status_code']}. Message: " . ($result['body']['message'] ?? 'No specific message.') . "</div>";
                // Detailed error reporting for colors
                if (isset($result['body']['results']) && is_array($result['body']['results'])) {
                    foreach ($result['body']['results'] as $index => $item_result) {
                        $original_color_name = $colors_data[$index]['name'] ?? 'Unknown';
                        if (isset($item_result['error'])) {
                            echo "<div class='status error'>- Failed to import color '{$original_color_name}': " . htmlspecialchars($item_result['error']) . "</div>";
                        } else {
                            echo "<div class='status success'>- Color '{$original_color_name}' already exists or imported successfully.</div>";
                        }
                    }
                } else {
                    echo "<pre>" . htmlspecialchars(print_r($result['body'], true)) . "</pre>";
                }
            }
        } else {
            echo "<div class='status info'>Skipping Color Import.</div>";
        }
    } else {
        echo "<div class='status info'>Skipping Color Import.</div>";
    }


    if ($import_models) {
        // --- 3. Import Models ---
        echo "<h2>3. Importing Models...</h2>";
        $models_data = read_json_file('data/models_temp.json');
        
        // We need the original brands.json data to map original brand_id (from models.json) to brand_name.
        $original_brands_data = read_json_file('data/brands.json');
        $original_brand_id_to_name_map = [];
        if (!empty($original_brands_data)) {
            foreach ($original_brands_data as $index => $brand_item) {
                // Assuming brand_id in models.json corresponds to (index + 1) in brands.json array
                $original_brand_id_to_name_map[$index + 1] = $brand_item['name'];
            }
        } else {
             echo "<div class='status error'>Could not load original brands.json to map model brand_ids. Model import skipped.</div>";
        }


        if (!empty($models_data)) {
            $success_count = 0;
            $fail_count = 0;
            foreach ($models_data as $model) {
                $original_brand_id_in_json = $model['brand_id'];
                $brand_name_for_model = $original_brand_id_to_name_map[$original_brand_id_in_json] ?? null;
                
                if ($brand_name_for_model && isset($brand_name_to_new_id_map[$brand_name_for_model])) {
                    $model['brand_id'] = $brand_name_to_new_id_map[$brand_name_for_model];
                    $result = call_api('POST', 'models.php', $model);
                    if ($result['status_code'] >= 200 && $result['status_code'] < 300) {
                        $success_count++;
                    } else {
                        $fail_count++;
                        echo "<div class='status error'>- Failed to import model '{$model['name']}' (Brand: {$brand_name_for_model}). Status: {$result['status_code']}. Message: " . ($result['body']['message'] ?? 'No specific message.') . "</div>";
                        echo "<pre>" . htmlspecialchars(print_r($result['body'], true)) . "</pre>";
                    }
                } else {
                    $fail_count++;
                     echo "<div class='status error'>- Failed to import model '{$model['name']}': Brand with original ID {$original_brand_id_in_json} (name: {$brand_name_for_model}) not found or not imported successfully.</div>";
                }
            }
            echo "<div class='status success'>Finished importing models. Success: {$success_count}, Failed: {$fail_count}</div>";
        }
    } else {
        echo "<div class='status info'>Skipping Model Import.</div>";
    }

    echo "<h1>Data Import Complete!</h1>";
    echo "<p>Please refresh your `pachin_ui` dashboard now.</p>";
}

echo "</body></html>";

?>