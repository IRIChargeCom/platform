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
jpg_path = os.path.join(os.path.dirname(__file__), "test_ua_real.jpg")

print(f"Converting {webp_path} to JPEG...")
with Image.open(webp_path) as img:
    if img.mode in ('RGBA', 'LA'):
        background = Image.new('RGB', img.size, (255, 255, 255))
        background.paste(img, mask=img.split()[-1])
        img = background
    elif img.mode != 'RGB':
        img = img.convert('RGB')
    img.save(jpg_path, 'JPEG', quality=90)

print(f"JPEG file created: {jpg_path} ({os.path.getsize(jpg_path)} bytes)")

# Get Upload URL
r = requests.post(f"{base_url}/requestSendFile", json={"type": "Image"})
upload_url = r.json().get('data', {}).get('upload_url')
if not upload_url:
    print("Failed to get upload_url")
    exit(1)
print(f"Upload URL: {upload_url}")

headers_base = {
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36",
    "Authorization": f"Bot {token}"
}

with open(jpg_path, "rb") as f:
    jpg_data = f.read()

# Test A: Multipart POST with valid JPEG + Browser UA
print("\n--- TEST A: Multipart POST with valid JPEG ---")
try:
    with open(jpg_path, "rb") as f:
        files = {"file": ("test_ua_real.jpg", f, "image/jpeg")}
        resp_a = requests.post(upload_url, files=files, headers=headers_base, timeout=15)
    print(f"Status A: {resp_a.status_code}")
    print(f"Response A: {resp_a.text[:200]}")
except Exception as e:
    print(f"Error A: {e}")

# Test B: Raw Binary POST with valid JPEG + Browser UA
print("\n--- TEST B: Raw Binary POST with valid JPEG ---")
try:
    headers_b = headers_base.copy()
    headers_b["Content-Type"] = "image/jpeg"
    headers_b["Content-Length"] = str(len(jpg_data))
    resp_b = requests.post(upload_url, data=jpg_data, headers=headers_b, timeout=15)
    print(f"Status B: {resp_b.status_code}")
    print(f"Response B: {resp_b.text[:200]}")
except Exception as e:
    print(f"Error B: {e}")

# Test C: Raw Binary PUT with valid JPEG + Browser UA
print("\n--- TEST C: Raw Binary PUT with valid JPEG ---")
try:
    headers_c = headers_base.copy()
    headers_c["Content-Type"] = "image/jpeg"
    headers_c["Content-Length"] = str(len(jpg_data))
    resp_c = requests.put(upload_url, data=jpg_data, headers=headers_c, timeout=15)
    print(f"Status C: {resp_c.status_code}")
    print(f"Response C: {resp_c.text[:200]}")
except Exception as e:
    print(f"Error C: {e}")

if os.path.exists(jpg_path):
    os.remove(jpg_path)
print("\nCleaned up temp JPG file.")
