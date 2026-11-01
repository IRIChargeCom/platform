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

# Create a small valid JPG file using Pillow
from PIL import Image
test_file_path = os.path.join(os.path.dirname(__file__), "test_ua.jpg")
with Image.new('RGB', (100, 100), color = (255, 0, 0)) as img:
    img.save(test_file_path, 'JPEG')

print(f"Created a valid JPG of size: {os.path.getsize(test_file_path)} bytes")

# Test with Browser User-Agent
headers = {
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36"
}

print("\n--- Method 1: Multipart POST with Browser UA ---")
try:
    with open(test_file_path, "rb") as f:
        files = {"file": ("test_ua.jpg", f, "image/jpeg")}
        resp = requests.post(upload_url, files=files, headers=headers, timeout=15)
    print(f"Status: {resp.status_code}")
    print(f"Response: {resp.text[:300]}")
except Exception as e:
    print(f"Error: {e}")

# Clean up
if os.path.exists(test_file_path):
    os.remove(test_file_path)
print("\nCleaned up file.")
