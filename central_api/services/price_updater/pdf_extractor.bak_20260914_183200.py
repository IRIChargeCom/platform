import re
import sys
import json
import os
import io

# Ensure UTF-8 output encoding on Windows consoles/subprocesses
if hasattr(sys.stdout, 'reconfigure'):
    sys.stdout.reconfigure(encoding='utf-8')
if hasattr(sys.stderr, 'reconfigure'):
    sys.stderr.reconfigure(encoding='utf-8')

try:
    import pdfplumber
except ImportError:
    print(json.dumps({"error": "pdfplumber is not installed"}))
    sys.exit(1)

# Mapping of Persian/Arabic digits to English
PERSIAN_ARABIC_DIGITS = {
    '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4',
    '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
    '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4',
    '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9',
}

def normalize_digits(text):
    if not text:
        return ""
    for k, v in PERSIAN_ARABIC_DIGITS.items():
        text = text.replace(k, v)
    return text

def parse_price(val):
    if not val:
        return None
    cleaned = normalize_digits(str(val)).strip()
    # Remove currency words, commas, dots, slashes, spaces
    cleaned = re.sub(r'[^0-9]', '', cleaned)
    if cleaned and len(cleaned) >= 4: # at least 1,000
        try:
            return float(cleaned)
        except ValueError:
            return None
    return None

def is_persian_char(char):
    cp = ord(char)
    return (0x0600 <= cp <= 0x06FF) or (0xFB50 <= cp <= 0xFDFF) or (0xFE70 <= cp <= 0xFEFF)

def normalize_persian_letters(text):
    """Normalize Arabic ye and kaf to Persian counterparts"""
    if not text:
        return ""
    text = text.replace('ي', 'ی').replace('ك', 'ک')
    return text

def fix_rtl_persian_text(text):
    """
    pdfplumber extracts Persian text in reverse visual order.
    E.g. 'هنادرم شوروك' -> 'کوروش مردانه'
         'ه نانز یسول' -> 'لوسی زنانه'
    """
    if not text:
        return ""
    text = normalize_digits(text).strip()
    
    # Check if text contains Persian characters
    persian_chars = [c for c in text if is_persian_char(c)]
    if not persian_chars:
        return text

    # Handle English words mixed in (e.g. LV, 238, etc.)
    # Lines split
    lines = text.split('\n')
    fixed_lines = []
    for line in lines:
        line = line.strip()
        if not line:
            continue
            
        # Reversing line
        reversed_line = line[::-1]
        
        # If there were English words that got reversed (like 'vl' -> 'lv'), fix them
        def fix_english_token(match):
            return match.group(0)[::-1]
        
        reversed_line = re.sub(r'[A-Za-z0-9]{2,}', fix_english_token, reversed_line)
        cleaned = re.sub(r'\s+', ' ', reversed_line).strip()
        fixed_lines.append(cleaned)

    result = " ".join(fixed_lines)
    result = normalize_persian_letters(result)

    # جدا کردن حروف از اعداد چسبیده: مثلا لوفو458 -> لوفو 458
    result = re.sub(r'([\u0600-\u06FF])(\d+)', r'\1 \2', result)
    result = re.sub(r'(\d+)([\u0600-\u06FF])', r'\1 \2', result)

    # ۱. ترمیم واژگان پرکاربرد شکسته شده به دلیل کرنینگ فونت در PDF
    replacements = [
        (r'\bپ\s*ال\s*س\b', 'پلاس'),
        (r'\bپال\s*س\b', 'پلاس'),
        (r'\bس\s*لاپ\b', 'پلاس'),
        (r'\bدخ\s+ترانه\b', 'دخترانه'),
        (r'\bدخ\s+تر\b', 'دختر'),
        (r'\bب\s+چه\b', 'بچه'),
        (r'\bبچ\s+ه\b', 'بچه'),
        (r'\bه\s+چب\b', 'بچه'),
        (r'\bگ\s+انه\b', 'گانه'),
        (r'\bگان\s+ه\b', 'گانه'),
        (r'\bبچه\s*گانه\b', 'بچه گانه'),
        (r'\bبچه\s*گان\s*ه\b', 'بچه گانه'),
        (r'\bبچه‌\s*گان\s*ه\b', 'بچه گانه'),
        (r'\bز\s+نانه\b', 'زنانه'),
        (r'\bزن\s+انه\b', 'زنانه'),
        (r'\bزنان\s+ه\b', 'زنانه'),
        (r'\bزنا\s+نه\b', 'زنانه'),
        (r'\bمردا\s+نه\b', 'مردانه'),
        (r'\bمرد\s+انه\b', 'مردانه'),
        (r'\bمر\s+دانه\b', 'مردانه'),
        (r'\bمردان\s+ه\b', 'مردانه'),
        (r'\bمیان\s+ه\b', 'میانه'),
        (r'\bپسران\s+ه\b', 'پسرانه'),
        (r'\bدختران\s+ه\b', 'دخترانه'),
        (r'\bنقل\s+ی\b', 'نقلی'),
        (r'\bچشم\s+ک\b', 'چشمک'),
        (r'\bقهوه\s+ا\s+ی\b', 'قهوه ای'),
        (r'\bانگشت\s*ی\b', 'انگشتی'),
        (r'\bایتک\s*ی\b', 'ایتکی'),
    ]
    for pattern, rep in replacements:
        result = re.sub(pattern, rep, result)

    # ۲. قانون عمومی پیوند حروف تک افتاده انتهایی (مثل: مشک ی -> مشکی، دلوی ن -> دلوین، پورا ن -> پوران)
    def join_trailing_single_letter(m):
        word = m.group(1)
        single_char = m.group(2)
        # استثنا: "آ" مثل "پانته آ" باید جدا بماند
        if single_char == 'آ':
            return f"{word} {single_char}"
        return f"{word}{single_char}"

    result = re.sub(r'\b([\u0600-\u06FF]{2,})\s+([کنیادتبرزجچحخدذرزژسشصضطظعغفقلموهی])\b', join_trailing_single_letter, result)

    result = re.sub(r'\s+', ' ', result).strip()
    return result

def extract_from_pdf(pdf_path):
    results = []
    
    if not os.path.isfile(pdf_path):
        return {"error": f"File not found: {pdf_path}", "items": []}

    try:
        with pdfplumber.open(pdf_path) as pdf:
            for page_idx, page in enumerate(pdf.pages):
                tables = page.extract_tables()
                for table in tables:
                    if not table or len(table) < 2:
                        continue
                        
                    header_row_idx = None
                    for r_idx, row in enumerate(table[:3]):
                        row_str = " ".join([str(c or '') for c in row])
                        if any(term in row_str for term in ['مان', 'غلبم', 'تمیق', 'لااك', 'کال']):
                            header_row_idx = r_idx
                            break
                    
                    data_rows = table[(header_row_idx + 1):] if header_row_idx is not None else table

                    for row in data_rows:
                        if not row or all(c is None or str(c).strip() == '' for c in row):
                            continue

                        # Check if this is a dual-table (like Papa with 10-11 columns)
                        if len(row) >= 10:
                            sub1 = [row[0], row[1], row[2], row[3], row[4]] if len(row) > 4 else []
                            sub2 = [row[6], row[7], row[8], row[9], row[10]] if len(row) > 10 else []

                            for sub in [sub1, sub2]:
                                if len(sub) >= 4:
                                    parsed = parse_row_papa(sub, page_idx + 1)
                                    if parsed:
                                        results.append(parsed)
                        elif len(row) >= 4:
                            parsed = parse_row_negaran(row, page_idx + 1)
                            if parsed:
                                results.append(parsed)
                                
    except Exception as e:
        return {"error": str(e), "items": results}

    return {"success": True, "total": len(results), "items": results}

def parse_pack_info(raw_str):
    """
    استخراج و تمیزسازی اطلاعات تعداد در کارتن/بسته
    تبدیل عبارات معکوس‌شده در PDF نظیر 'جوز16' به '16 جفت' و 'ددع6' به '6 عدد'
    """
    if not raw_str:
        return {"raw": "", "qty": None, "unit": "", "formatted": ""}
    norm = normalize_digits(str(raw_str)).strip()
    m_num = re.search(r'\d+', norm)
    qty = int(m_num.group(0)) if m_num else None
    
    # تشخیص واحد با در نظر گرفتن متون برعکس‌شده در استخراج RTL
    unit = "جفت"  # پیش‌فرض در صنعت صندل و کفش
    if any(k in norm for k in ['ددع', 'عدد']):
        unit = "عدد"
    elif any(k in norm for k in ['جوز', 'زوج', 'جفت']):
        unit = "جفت"
    elif 'بسته' in norm:
        unit = "بسته"
        
    formatted = f"{qty} {unit}" if qty else norm
    return {
        "raw": raw_str,
        "qty": qty,
        "unit": unit,
        "formatted": formatted
    }

def parse_row_papa(sub, page_num):
    price = None
    name = ""
    code = ""
    size_or_pack = ""

    for cell in sub:
        if cell is None:
            continue
        c_str = str(cell).strip()
        p = parse_price(c_str)
        if p and price is None and p > 50000:
            price = p
        elif any(term in c_str for term in ['جوز', 'ددع', 'بسته', 'جفت']):
            size_or_pack = c_str
        elif re.match(r'^[A-Za-z][0-9]+$', c_str):
            code = c_str
        elif any(is_persian_char(ch) for ch in c_str):
            name = c_str

    if price and name:
        fixed_name = fix_rtl_persian_text(name)
        pack_meta = parse_pack_info(size_or_pack)
        return {
            "raw_name": name,
            "name": fixed_name,
            "code": code,
            "pack_info": pack_meta["formatted"],
            "pack_qty": pack_meta["qty"],
            "pack_unit": pack_meta["unit"],
            "raw_price": price,
            "page": page_num
        }
    return None

def parse_row_negaran(row, page_num):
    if len(row) >= 5:
        size_range = normalize_digits(str(row[0] or '')).replace('_', '-').replace(' ', '')
        price = parse_price(str(row[1] or ''))
        pack_count = str(row[2] or '').strip()
        name = str(row[3] or '').strip()
    else:
        price = None
        name = ""
        size_range = ""
        pack_count = ""

        for cell in row:
            if cell is None:
                continue
            c_str = str(cell).strip()
            p = parse_price(c_str)
            if p and price is None and p > 50000:
                price = p
            elif re.search(r'\d+[\-_]\s*\d+', c_str):
                size_range = normalize_digits(c_str).replace('_', '-').replace(' ', '')
            elif re.match(r'^\d+$', c_str) and int(c_str) < 100:
                pack_count = c_str
            elif any(is_persian_char(ch) for ch in c_str):
                name = c_str

    if price and name:
        fixed_name = fix_rtl_persian_text(name)
        pack_meta = parse_pack_info(pack_count)
        return {
            "raw_name": name,
            "name": fixed_name,
            "size_range": size_range,
            "pack_info": pack_meta["formatted"],
            "pack_qty": pack_meta["qty"],
            "pack_unit": pack_meta["unit"],
            "raw_price": price,
            "page": page_num
        }
    return None

if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(json.dumps({"error": "Please provide PDF path as argument"}))
        sys.exit(1)
        
    pdf_path = sys.argv[1]
    res = extract_from_pdf(pdf_path)
    print(json.dumps(res, ensure_ascii=False, indent=2))
