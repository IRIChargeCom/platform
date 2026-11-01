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

def fix_rtl_persian_text(text, dynamic_corrections=None):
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
        (r'\bآیالر\b', 'آیلار'),
        (r'\bکالسیک\b', 'کلاسیک'),
        (r'\bپالس\b', 'پلاس'),
        (r'\bآنجال\b', 'آنجلا'),
    ]
    for pattern, rep in replacements:
        result = re.sub(pattern, rep, result)

    # ۲. ترمیم عمومی لیگاتور برعکس‌شده لام-الف (لا به صورت ال ذخیره شده در پی‌دی‌اف: میالن -> میلان، سبالن -> سبلان، ترالن -> ترلان)
    result = re.sub(r'([بپتثجچحخدذرزژسشصضطظعغفقکگلمنوهی])الن\b', r'\1لان', result)

    # ۲. قانون عمومی پیوند حروف تک افتاده انتهایی (مثل: مشک ی -> مشکی، دلوی ن -> دلوین، پورا ن -> پوران)
    def join_trailing_single_letter(m):
        word = m.group(1)
        single_char = m.group(2)
        # استثنا: "آ" مثل "پانته آ" باید جدا بماند
        if single_char == 'آ':
            return f"{word} {single_char}"
        return f"{word}{single_char}"

    result = re.sub(r'\b([\u0600-\u06FF]{2,})\s+([کنیادتبرزجچحخدذرزژسشصضطظعغفقلموهی])\b', join_trailing_single_letter, result)

    # ۳. اعمال واژه‌نامه پویا و تصحیح کلمات ثبت‌شده در دیتابیس توسط کاربر
    if dynamic_corrections:
        for corr in dynamic_corrections:
            w_wrong = corr.get('wrong_word')
            w_correct = corr.get('correct_word')
            is_reg = corr.get('is_regex', 0)
            if not w_wrong or not w_correct:
                continue
            if is_reg:
                try:
                    result = re.sub(w_wrong, w_correct, result)
                except Exception:
                    pass
            else:
                result = re.sub(r'\b' + re.escape(w_wrong) + r'\b', w_correct, result)
                if w_wrong in result:
                    result = result.replace(w_wrong, w_correct)

    result = re.sub(r'\s+', ' ', result).strip()
    return result

def parse_sub_zeytoon(chunk, page_num, dynamic_corrections=None):
    """استخراج قلم از زیرجدول‌های ۳ ستونه زیتون [قیمت، کارتن، نام]"""
    if len(chunk) < 3:
        return None
    c0, c1, c2 = chunk[0], chunk[1], chunk[2]
    price = parse_price(c0)
    pack_raw = c1
    name_raw = c2
    if not price:
        price = parse_price(c2)
        name_raw = c0
        
    if not price or not name_raw:
        return None
    name_str = str(name_raw).strip()
    if not any(is_persian_char(c) for c in name_str):
        return None
    
    fixed_name = fix_rtl_persian_text(name_str, dynamic_corrections=dynamic_corrections)
    pack_meta = parse_pack_info(pack_raw)
    return {
        "raw_name": name_str,
        "name": fixed_name,
        "raw_price": price,
        "pack_info": pack_meta["formatted"],
        "pack_qty": pack_meta["qty"],
        "pack_unit": pack_meta["unit"],
        "page": page_num
    }

def parse_sub_payon(chunk, page_num, dynamic_corrections=None):
    """استخراج قلم از زیرجدول‌های ۲ یا ۳ ستونه پایون [قیمت، شرح (نام + سایز + کارتن)، ردیف]"""
    if not chunk or len(chunk) < 2:
        return None
    c0 = chunk[0]
    c1 = chunk[1]
    
    price = parse_price(c0)
    desc = c1
    if not price:
        price = parse_price(c1)
        desc = c0
    
    if not price or not desc:
        return None
    
    desc_str = str(desc).strip()
    if not any(is_persian_char(c) for c in desc_str):
        return None
        
    raw_desc = desc_str
    
    # ۱. استخراج بازه سایز: مثلاً 45-40 یا 23-30
    size_m = re.search(r'(\d{2}\s*[\-_]\s*\d{2})', normalize_digits(desc_str))
    size_range = ""
    if size_m:
        size_range = size_m.group(1).replace(' ', '').replace('_', '-')
        desc_str = desc_str.replace(size_m.group(0), ' ')
        
    # ۲. استخراج اطلاعات کارتن/بسته: مثلاً تفج 20 یا یددع 5
    pack_m = re.search(r'(\d+\s*تفج|تفج\s*\d+|یددع\s*\d+|\d+\s*یددع|جوز\s*\d+|\d+\s*جوز|جفت\s*\d+|\d+\s*جفت)', desc_str)
    pack_info = ""
    pack_qty = None
    pack_unit = ""
    if pack_m:
        p_res = parse_pack_info(pack_m.group(0))
        pack_info = p_res["formatted"]
        pack_qty = p_res["qty"]
        pack_unit = p_res["unit"]
        desc_str = desc_str.replace(pack_m.group(0), ' ')
        
    # ۳. تمیزسازی کلمات نشانگر سایز و پرانتزها
    desc_str = re.sub(r'[\(\)\[\]]', ' ', desc_str)
    desc_str = re.sub(r'\b(زیاس|سایز)\b', ' ', desc_str)
    desc_str = re.sub(r'\s+', ' ', desc_str).strip()
    
    # ترمیم گلیف‌های فونت معکوس پایون
    desc_str = desc_str.replace('هنانرخد', 'هنارتخد')
    
    fixed_name = fix_rtl_persian_text(desc_str, dynamic_corrections=dynamic_corrections)
    if not fixed_name or not any(is_persian_char(c) for c in fixed_name):
        return None
        
    return {
        "raw_name": raw_desc,
        "name": fixed_name,
        "size_range": size_range,
        "raw_price": price,
        "pack_info": pack_info,
        "pack_qty": pack_qty,
        "pack_unit": pack_unit,
        "page": page_num
    }

def extract_from_pdf(pdf_path, dynamic_corrections=None):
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
                        if any(term in row_str for term in ['مان', 'غلبم', 'تمیق', 'لااك', 'کال', 'هحفص', 'شرح']):
                            header_row_idx = r_idx
                            break
                    
                    data_rows = table[(header_row_idx + 1):] if header_row_idx is not None else table

                    for row in data_rows:
                        if not row or all(c is None or str(c).strip() == '' for c in row):
                            continue

                        col_count = len(row)

                        # الگوی ۱: جدول ۱۲ ستونه (الگوی زیتون: ۴ زیرجدول ۳ ستونه [قیمت, کارتن, نام])
                        if col_count >= 12:
                            for offset in [0, 3, 6, 9]:
                                sub = [row[offset], row[offset+1], row[offset+2]]
                                parsed = parse_sub_zeytoon(sub, page_idx + 1, dynamic_corrections=dynamic_corrections)
                                if parsed:
                                    results.append(parsed)

                        # الگوی ۲: جدول ۱۰ تا ۱۱ ستونه (الگوی پاپا: ۲ زیرجدول ۵ ستونه با کد کالا)
                        elif col_count >= 10:
                            sub1 = [row[0], row[1], row[2], row[3], row[4]] if len(row) > 4 else []
                            sub2 = [row[6], row[7], row[8], row[9], row[10]] if len(row) > 10 else [row[5], row[6], row[7], row[8], row[9]] if len(row) >= 10 else []

                            for sub in [sub1, sub2]:
                                if len(sub) >= 4:
                                    parsed = parse_row_papa(sub, page_idx + 1, dynamic_corrections=dynamic_corrections)
                                    if parsed:
                                        results.append(parsed)

                        # الگوی ۳: جدول ۶ تا ۷ ستونه (الگوی پایون دوزیرجدولی: ۲ زیرجدول ۳ ستونه [قیمت, شرح, ردیف])
                        elif col_count >= 6:
                            sub1 = [row[0], row[1], row[2] if len(row) > 2 else None]
                            sub2 = [row[3], row[4], row[5] if len(row) > 5 else None]
                            for sub in [sub1, sub2]:
                                parsed = parse_sub_payon(sub, page_idx + 1, dynamic_corrections=dynamic_corrections)
                                if parsed:
                                    results.append(parsed)

                        # الگوی ۳b: جدول ۳ ستونه (الگوی پایون تک‌زیرجدولی: [قیمت, شرح+سایز+کارتن, ردیف])
                        # این الگو در لیست‌های جدیدتر پایون (مثل مهر ۱۴۰۵) استفاده می‌شود
                        elif col_count == 3:
                            parsed = parse_sub_payon(row, page_idx + 1, dynamic_corrections=dynamic_corrections)
                            if parsed:
                                results.append(parsed)

                        # الگوی ۴: جدول ۴ تا ۵ ستونه (الگوی نگاران و جدول استاندارد تک‌ستونه)
                        elif col_count >= 4:
                            parsed = parse_row_negaran(row, page_idx + 1, dynamic_corrections=dynamic_corrections)
                            if parsed:
                                results.append(parsed)
                                
    except Exception as e:
        return {"error": str(e), "items": results}

    # تشخیص خودکار اقلام تکراری در فایل (Duplicate Detection)
    # بررسی یکسان بودن ۱۰۰٪ کلمات نام نرمال‌شده با حفظ تفکیک رده‌های زنانه/مردانه/بچگانه
    seen_exact_names = {}
    duplicate_count = 0
    for idx, itm in enumerate(results):
        norm_name = normalize_persian_letters(normalize_digits(itm.get("name", ""))).strip().lower()
        norm_name = re.sub(r'\s+', ' ', norm_name)
        if norm_name in seen_exact_names:
            prev_idx = seen_exact_names[norm_name]
            itm["is_duplicate"] = True
            itm["duplicate_of_name"] = results[prev_idx].get("name", "")
            itm["duplicate_of_code"] = results[prev_idx].get("code", "")
            itm["duplicate_of_row"] = prev_idx + 1
            duplicate_count += 1
        else:
            seen_exact_names[norm_name] = idx
            itm["is_duplicate"] = False

    return {
        "success": True, 
        "total": len(results), 
        "duplicate_count": duplicate_count,
        "items": results
    }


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

def parse_row_papa(sub, page_num, dynamic_corrections=None):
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
        fixed_name = fix_rtl_persian_text(name, dynamic_corrections=dynamic_corrections)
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

def parse_row_negaran(row, page_num, dynamic_corrections=None):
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
        fixed_name = fix_rtl_persian_text(name, dynamic_corrections=dynamic_corrections)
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
    dynamic_corrections = None

    # Check for optional corrections file or JSON string
    if len(sys.argv) >= 3:
        corr_arg = sys.argv[2]
        try:
            if os.path.isfile(corr_arg):
                with open(corr_arg, 'r', encoding='utf-8') as f:
                    dynamic_corrections = json.load(f)
            else:
                dynamic_corrections = json.loads(corr_arg)
        except Exception as e:
            pass

    res = extract_from_pdf(pdf_path, dynamic_corrections=dynamic_corrections)
    print(json.dumps(res, ensure_ascii=False, indent=2))
