import os
import requests
import json

token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
base_url = f"https://botapi.rubika.ir/v3/{token}"

# Step 1: Request Upload URL
print("=== Requesting Upload URL ===")
r = requests.post(f"{base_url}/requestSendFile", json={"type": "Image"})
print(f"RequestSendFile Code: {r.status_code}")
print(f"RequestSendFile Response: {r.text}")

res = r.json()
upload_url = res.get('data', {}).get('upload_url')
if not upload_url:
    print("Could not get upload_url from Rubika.")
    exit(1)

# Create a small dummy file (10 bytes)
test_file_path = os.path.join(os.path.dirname(__file__), "test_dummy.jpg")
with open(test_file_path, "wb") as f:
    f.write(b"1234567890")

print(f"\nCreated dummy file for testing: {test_file_path}")

# Method A: Multipart POST (Standard)
print("\n--- Method A: Multipart POST ---")
try:
    with open(test_file_path, "rb") as f:
        files = {"file": ("test_dummy.jpg", f, "image/jpeg")}
        resp_a = requests.post(upload_url, files=files, timeout=10)
    print(f"Status: {resp_a.status_code}")
    print(f"Response: {resp_a.text[:200]}")
except Exception as e:
    print(f"Error: {e}")

# Method B: Raw Binary POST
print("\n--- Method B: Raw Binary POST ---")
try:
    with open(test_file_path, "rb") as f:
        data = f.read()
    headers = {
        "Content-Type": "image/jpeg",
        "Content-Length": str(len(data))
    }
    resp_b = requests.post(upload_url, data=data, headers=headers, timeout=10)
    print(f"Status: {resp_b.status_code}")
    print(f"Response: {resp_b.text[:200]}")
except Exception as e:
    print(f"Error: {e}")

# Method C: Raw Binary PUT
print("\n--- Method C: Raw Binary PUT ---")
try:
    with open(test_file_path, "rb") as f:
        data = f.read()
    headers = {
        "Content-Type": "image/jpeg",
        "Content-Length": str(len(data))
    }
    resp_c = requests.put(upload_url, data=data, headers=headers, timeout=10)
    print(f"Status: {resp_c.status_code}")
    print(f"Response: {resp_c.text[:200]}")
except Exception as e:
    print(f"Error: {e}")

# Clean up
if os.path.exists(test_file_path):
    os.remove(test_file_path)
print("\nCleaned up dummy file.")
