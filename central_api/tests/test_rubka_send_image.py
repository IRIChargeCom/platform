import inspect
from rubka import Bot
import os
import glob
from PIL import Image

token = "BFIDHH0MSKXWEPERVOJFBGPTVHFHANIZSVGJYYNBOZOTISBFEEMVCJRSVPTXGUFU"
chat_id = "b0pHAl0h9V06934a3486284c8ccaad7c"

# Print Bot init signature
print("Bot __init__ signature:")
print(inspect.signature(Bot.__init__))

# Create a small JPEG image
uploads_dir = "d:/xampp/htdocs/wp-content/uploads/2025/12"
webp_files = glob.glob(os.path.join(uploads_dir, "*.webp"))
if not webp_files:
    print("No WebP files found.")
    exit(1)

webp_path = webp_files[0]
jpg_path = os.path.join(os.path.dirname(__file__), "test_rubka_lib.jpg")

print(f"Converting {webp_path} to JPEG...")
with Image.open(webp_path) as img:
    if img.mode in ('RGBA', 'LA'):
        background = Image.new('RGB', img.size, (255, 255, 255))
        background.paste(img, mask=img.split()[-1])
        img = background
    elif img.mode != 'RGB':
        img = img.convert('RGB')
    img.save(jpg_path, 'JPEG', quality=90)

print(f"JPEG file created: {jpg_path}")

try:
    bot = Bot(token=token)
    print("Created Bot instance.")
    
    # Try uploading and sending
    print(f"Sending file to chat {chat_id}...")
    res = bot.send_file(
        chat_id=chat_id,
        path=jpg_path,
        caption="تست ارسال تصویر با کتابخانه Rubka"
    )
    print("Result:")
    print(res)
except Exception as e:
    print("Error during send_file:", e)

if os.path.exists(jpg_path):
    os.remove(jpg_path)
    print("Cleaned up temp JPG.")
