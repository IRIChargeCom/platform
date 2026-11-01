import os
import glob
import requests
from PIL import Image

token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
base_url = f"https://botapi.rubika.ir/v3/{token}"

# Find WebP and convert to JPEG
uploads_dir = "d:/xampp/htdocs/wp-content/uploads/2025/12"
webp_files = glob.glob(os.path.join(uploads_dir, "*.webp"))
if not webp_files:
    print("No WebP files found.")
    exit(1)

webp_path = webp_files[0]
jpg_path = os.path.join(os.path.dirname(__file__), "test_http.jpg")

with Image.open(webp_path) as img:
    if img.mode in ('RGBA', 'LA'):
        background = Image.new('RGB', img.size, (255, 255, 255))
        background.paste(img, mask=img.split()[-1])
        img = background
    elif img.mode != 'RGB':
        img = img.convert('RGB')
    img.save(jpg_path, 'JPEG', quality=90)

# Get Upload URL
r = requests.post(f"{base_url}/requestSendFile", json={"type": "Image"})
upload_url = r.json().get('data', {}).get('upload_url')
if not upload_url:
    print("Failed to get upload_url")
    exit(1)

# Convert HTTPS to HTTP
http_upload_url = upload_url.replace("https://", "http://")
print(f"Original URL: {upload_url}")
print(f"HTTP URL:     {http_upload_url}")

headers = {
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36"
}

print("\n--- TEST: HTTP Upload ---")
try:
    with open(jpg_path, "rb") as f:
        files = {"file": ("test_http.jpg", f, "image/jpeg")}
        resp = requests.post(http_upload_url, files=files, headers=headers, timeout=15)
    print(f"Status: {resp.status_code}")
    print(f"Response: {resp.text[:300]}")
except Exception as e:
    print(f"Error: {e}")

if os.path.exists(jpg_path):
    os.remove(jpg_path)
print("\nCleaned up file.")
