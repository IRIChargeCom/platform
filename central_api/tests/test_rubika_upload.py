import os
import requests
import json
import time

token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
chat_id = "b0pHAl0h9V06934a3486284c8ccaad7c"
base_url = f"https://botapi.rubika.ir/v3/{token}"

print("=== STEP 1: requestSendFile ===")
r = requests.post(f"{base_url}/requestSendFile", json={"type": "Image"})
print(f"HTTP Code: {r.status_code}")
print(f"Response: {r.text}")

res = r.json()
upload_url = res.get('data', {}).get('upload_url')
if not upload_url:
    print("Failed to get upload_url")
    exit(1)

# Create a test image file
test_file_path = os.path.join(os.path.dirname(__file__), "temp_test_py.png")
with open(test_file_path, "wb") as f:
    # Write a minimal valid 1x1 PNG pixel
    f.write(b'\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15c4\x00\x00\x00\rIDATx\x9cc`\x00\x01\x00\x00\x05\x00\x01\r\n-\xb4\x00\x00\x00\x00IEND\xaeB`\x82')

print(f"\nCreated temp image: {test_file_path}")

print("\n=== STEP 2: Upload File to upload_url ===")
with open(test_file_path, "rb") as f:
    files = {"file": ("test_py.png", f, "image/png")}
    r_upload = requests.post(upload_url, files=files)
    
print(f"HTTP Code: {r_upload.status_code}")
print(f"Response Headers: {dict(r_upload.headers)}")
print(f"Response: {r_upload.text}")

try:
    upload_res = r_upload.json()
    print("Parsed Upload Response:")
    print(json.dumps(upload_res, indent=2))
except Exception as e:
    print(f"Failed to parse json: {e}")

# Clean up
if os.path.exists(test_file_path):
    os.remove(test_file_path)
