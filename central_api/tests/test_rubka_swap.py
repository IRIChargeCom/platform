from rubka import Bot
import os
from PIL import Image

token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
chat_id = "b0pHAl0h9V06934a3486284c8ccaad7c"

# Create a small JPEG (1KB)
jpg_path = os.path.join(os.path.dirname(__file__), "test_swap_lib.jpg")
img = Image.new('RGB', (100, 100), color = 'green')
img.save(jpg_path, 'JPEG')

try:
    bot = Bot(token=token)
    
    # Monkeypatch get_upload_url to replace rubika.ir with iranlms.ir
    original_get_upload_url = bot.get_upload_url
    def patched_get_upload_url(media_type):
        url = original_get_upload_url(media_type)
        swapped = url.replace("messengerg2f1.rubika.ir", "messengerg2f1.iranlms.ir")
        print(f"Patched upload URL: {url} -> {swapped}")
        return swapped
        
    bot.get_upload_url = patched_get_upload_url
    
    print("Sending file using patched Rubka library...")
    res = bot.send_file(
        chat_id=chat_id,
        path=jpg_path,
        caption="تست ارسال تصویر با ساب‌دومین iranlms.ir"
    )
    print("Result:")
    print(res)
    
except Exception as e:
    print("Error during patched rubka send:", e)

if os.path.exists(jpg_path):
    os.remove(jpg_path)
