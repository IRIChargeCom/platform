import os
import requests

token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
base_url = f"https://botapi.rubika.ir/v3/{token}"

print("=== Requesting Upload URL ===")
r = requests.post(f"{base_url}/requestSendFile", json={"type": "Image"})
print(f"RequestSendFile Code: {r.status_code}")
res = r.json()
upload_url = res.get('data', {}).get('upload_url')
if not upload_url:
    print("Could not get upload_url from Rubika.")
    exit(1)

# Use the real valid PNG image from the uploads directory
real_image_path = "d:/xampp/htdocs/wp-content/uploads/2025/12/054D4B83-477E-409E-82CF-80E9DB5A8C4B-430x430.png"
if not os.path.exists(real_image_path):
    print(f"Real image not found at: {real_image_path}")
    exit(1)

print(f"Using real image: {real_image_path}")
print(f"Size: {os.path.getsize(real_image_path)} bytes")

headers = {
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36"
}

print("\n--- Uploading Real PNG Image ---")
try:
    with open(real_image_path, "rb") as f:
        files = {"file": ("product_image.png", f, "image/png")}
        resp = requests.post(upload_url, files=files, headers=headers, timeout=20)
    print(f"Status: {resp.status_code}")
    print(f"Response: {resp.text[:300]}")
except Exception as e:
    print(f"Error: {e}")
