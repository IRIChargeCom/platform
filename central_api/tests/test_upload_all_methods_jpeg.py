import os
import glob
import requests
from PIL import Image

# -----------------------------------------------------------------------------
# تنظیمات عمومی
# -----------------------------------------------------------------------------
# توکن روبات (از BotFather دریافت شده)
TOKEN = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
BASE_URL = f"https://botapi.rubika.ir/v3/{TOKEN}"

# مسیر پوشه‌ی آپلودها (در اینجا از پوشه‌ی وب‌سایت استفاده می‌کنیم)
UPLOADS_DIR = "d:/xampp/htdocs/wp-content/uploads/2025/12"

# انتخاب یک تصویر JPEG واقعی برای تست
# اگر قبلاً یک فایل JPEG تبدیل شده وجود ندارد، ابتدا یک WebP را به JPEG تبدیل می‌کنیم
WEBP_FILES = glob.glob(os.path.join(UPLOADS_DIR, "*.webp"))
if not WEBP_FILES:
    raise FileNotFoundError("هیچ فایل WebP ای در مسیر پیدا نشد.")

# استفاده از اولین WebP موجود
webp_path = WEBP_FILES[0]
jpeg_path = os.path.join(os.path.dirname(__file__), "test_upload_all.jpeg")

# تبدیل WebP به JPEG (در صورت نیاز)
print(f"در حال تبدیل {webp_path} به JPEG...")
with Image.open(webp_path) as img:
    if img.mode in ("RGBA", "LA"):
        background = Image.new("RGB", img.size, (255, 255, 255))
        background.paste(img, mask=img.split()[-1])
        img = background
    elif img.mode != "RGB":
        img = img.convert("RGB")
    img.save(jpeg_path, "JPEG", quality=90)

print(f"فایل JPEG ایجاد شد: {jpeg_path} ({os.path.getsize(jpeg_path)} بایت)")

# -----------------------------------------------------------------------------
# دریافت URL آپلود از متد requestSendFile
# -----------------------------------------------------------------------------
print("\nدر حال درخواست URL آپلود از روش requestSendFile...")
resp = requests.post(f"{BASE_URL}/requestSendFile", json={"type": "Image"})
if resp.status_code != 200:
    raise RuntimeError(f"خطای درخواست URL آپلود: {resp.status_code} - {resp.text}")

upload_url = resp.json().get("data", {}).get("upload_url")
if not upload_url:
    raise RuntimeError("فیلد upload_url در پاسخ یافت نشد.")

print(f"URL آپلود دریافت شد: {upload_url}")

# هدرهای پایه (User‑Agent) – توکن در URL موجود است، نیازی به Authorization نیست
BASE_HEADERS = {
    "User-Agent": "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36"
}

# بارگذاری فایل JPEG به روش‌های مختلف
with open(jpeg_path, "rb") as f:
    jpeg_data = f.read()

# -----------------------------------------------------------------------------
# تست A – Multipart POST (فرمت استاندارد برای تصاویر)
# -----------------------------------------------------------------------------
print("\n--- تست A: Multipart POST با JPEG معتبر ---")
try:
    with open(jpeg_path, "rb") as f:
        files = {"file": ("test_upload_all.jpeg", f, "image/jpeg")}
        resp_a = requests.post(upload_url, files=files, headers=BASE_HEADERS, timeout=20)
    print(f"کد وضعیت A: {resp_a.status_code}")
    print(f"متن پاسخ A (اولین 300 کاراکتر):\n{resp_a.text[:300]}")
except Exception as e:
    print(f"خطای A: {e}")

# -----------------------------------------------------------------------------
# تست B – Raw Binary POST
# -----------------------------------------------------------------------------
print("\n--- تست B: Raw Binary POST با JPEG معتبر ---")
try:
    headers_b = BASE_HEADERS.copy()
    headers_b["Content-Type"] = "image/jpeg"
    headers_b["Content-Length"] = str(len(jpeg_data))
    resp_b = requests.post(upload_url, data=jpeg_data, headers=headers_b, timeout=20)
    print(f"کد وضعیت B: {resp_b.status_code}")
    print(f"متن پاسخ B (اولین 300 کاراکتر):\n{resp_b.text[:300]}")
except Exception as e:
    print(f"خطای B: {e}")

# -----------------------------------------------------------------------------
# تست C – Raw Binary PUT
# -----------------------------------------------------------------------------
print("\n--- تست C: Raw Binary PUT با JPEG معتبر ---")
try:
    headers_c = BASE_HEADERS.copy()
    headers_c["Content-Type"] = "image/jpeg"
    headers_c["Content-Length"] = str(len(jpeg_data))
    resp_c = requests.put(upload_url, data=jpeg_data, headers=headers_c, timeout=20)
    print(f"کد وضعیت C: {resp_c.status_code}")
    print(f"متن پاسخ C (اولین 300 کاراکتر):\n{resp_c.text[:300]}")
except Exception as e:
    print(f"خطای C: {e}")

# تمیزکاری – حذف فایل موقت JPEG
if os.path.exists(jpeg_path):
    os.remove(jpeg_path)
    print("\nفایل موقت JPEG حذف شد.")

# پایان اسکریپت
print("\n--- تمام تست‌ها به پایان رسید ---")
