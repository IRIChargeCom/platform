import requests
import os
from PIL import Image

# تنظیمات ربات روبیکای شما
TOKEN = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
REQUEST_URL = f"https://botapi.rubika.ir/v3/{TOKEN}/requestSendFile"

def run_test():
    print("==================================================")
    print("شروع تست آپلود فایل در سرورهای روبیکا...")
    print("==================================================")

    # مرحله ۱: درخواست لینک آپلود از سرور روبیکا
    print("مرحله ۱: در حال درخواست لینک آپلود (requestSendFile)...")
    try:
        r = requests.post(REQUEST_URL, json={"type": "Image"}, timeout=10)
        print(f"کد وضعیت مرحله ۱: {r.status_code}")
        
        if r.status_code != 200:
            print(f"❌ خطا در دریافت لینک آپلود: {r.text}")
            return
            
        data = r.json()
        upload_url = data.get("data", {}).get("upload_url")
        print(f"✅ لینک آپلود دریافت شد:\n{upload_url}\n")
    except Exception as e:
        print(f"❌ خطای شبکه یا تایم‌اوت در مرحله ۱: {e}")
        return

    # ساخت یک فایل عکس کوچک موقت جهت تست
    temp_img_path = "temp_test_image.jpg"
    img = Image.new('RGB', (100, 100), color='green')
    img.save(temp_img_path, 'JPEG')
    file_size = os.path.getsize(temp_img_path)
    print(f"فایل موقت تست ایجاد شد (حجم: {file_size} بایت)")

    # مرحله ۲: تلاش برای آپلود فایل به لینک دریافت شده
    print("مرحله ۲: در حال ارسال (POST) فایل به سرور آپلود روبیکا...")
    try:
        with open(temp_img_path, 'rb') as f:
            files = {
                'file': ('test.jpg', f, 'application/octet-stream')
            }
            # قطع هدر Expect برای تست عدم سازگاری سرور
            headers = {
                "Expect": ""
            }
            resp = requests.post(upload_url, files=files, headers=headers, timeout=15)
            print(f"کد وضعیت پاسخ آپلود: {resp.status_code}")
            
            if resp.status_code == 200:
                resp_data = resp.json()
                file_id = resp_data.get('data', {}).get('file_id')
                if file_id:
                    print("==================================================")
                    print(f"🎉 موفقیت‌آمیز! فایل با موفقیت آپلود شد.")
                    print(f"شناسه فایل (File ID): {file_id}")
                    print("==================================================")
                else:
                    print(f"⚠️ آپلود موفقیت‌آمیز بود ولی شناسه فایل برگشت داده نشد: {resp.text}")
            else:
                print("==================================================")
                print(f"❌ آپلود ناموفق بود! سرور خطای {resp.status_code} بازگرداند.")
                print("جزئیات خطای سرور:")
                print(resp.text[:300])
                print("==================================================")
                
    except Exception as e:
        print(f"❌ خطا در هنگام آپلود فایل: {e}")
        
    finally:
        # حذف فایل موقت
        if os.path.exists(temp_img_path):
            os.remove(temp_img_path)
            print("فایل موقت تست حذف شد.")

if __name__ == "__main__":
    run_test()
