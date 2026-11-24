#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
Modular AI Bundle Generator for Pachin Codebase
Generates clean, categorized, <= 200 KB bundle files inside `ai_bundles/`
with exact source line numbers, secret redaction, SQL schema-only extraction,
and strict file-boundary chunking (`_part1.txt`, `_part2.txt`, ...).
"""

import os
import re
import sys
import shutil
from pathlib import Path

if sys.platform == 'win32':
    try:
        sys.stdout.reconfigure(encoding='utf-8')
        sys.stderr.reconfigure(encoding='utf-8')
    except Exception:
        pass

# Stay strictly below 200 KB (both 200,000 bytes decimal and 200 * 1024 KiB)
MAX_BUNDLE_BYTES = 195 * 1024

ROOT_DIR = Path(__file__).resolve().parent
OUTPUT_DIR = ROOT_DIR / 'ai_bundles'

# ---------------------------------------------------------------------------
# Exclusions (Approved Stage 1 Audit + Asset Rules)
# ---------------------------------------------------------------------------
EXCLUDE_DIRS = {
    '.git',
    'wordpress',
    'app',
    'ai_bundles',
    'tests',
    'vendor',
    'node_modules',
    '__pycache__',
    '.venv',
    'venv',
    '.idea',
    '.vscode',
    'bin',
    'obj',
    'cgi-bin',
    '.well-known',
}

EXCLUDE_EXTENSIONS = {
    '.css', '.js',
    '.apk', '.png', '.jpg', '.jpeg', '.gif', '.ico', '.svg',
    '.pdf', '.woff', '.woff2', '.ttf', '.eot', '.otf',
    '.zip', '.rar', '.7z', '.tar', '.gz',
    '.exe', '.dll', '.so', '.dylib', '.pyc', '.pdb', '.docx',
    '.crt', '.log',
}

# Exact relative paths (forward slashes) to exclude
EXCLUDE_EXACT_PATHS = {
    'PROJECT_TRACKER_AND_INDEX.md',
    'central_api/config/sup_database.txt',
    'central_api/doc/bale_bot_api.md',
    'central_api/update_messenger_queue_schema.php',
    'central_api/check_channels.php',
    'central_api/check_products.php',
    'central_api/check_queue_status.php',
    'central_api/describe_messenger_queue.php',
    'central_api/api/debug_ai.php',
    'central_api/api/debug_last_order.php',
    'central_api/api/debug_order_flow.php',
    'central_api/api/debug_tags.php',
    'central_api/api/diagnose_rubika.php',
    'central_api/api/product_importer_debug_proxy.php',
    'central_api/api/fix_colors.php',
    'central_api/api/fix_schema.php',
    'central_api/api/fix_schema_and_data.php',
    'hesabix/hesabix-api.postman_collection.json',
    'database/02_dafeir_siteasli_wordpress_sample.sql',
    'pachin_ui/cert_install.php',
    'pachin_ui/stock_take_wizard.php',
    'pachin_ui/telegram_users version 1.php',
    'pachin_ui/login_last.php',
    'pachin_ui/config جدید.php',
    'pachin_ui/config-2.php',
    'pachin_ui/variant_confirmation.php',
    'pachin_ui/create_attribute_table.php',
    'pachin_ui/setup_assets.php',
    'pachin_ui/error_log',
    'pachin_ui/rootCA.crt',
    'pachin_agent/dotnet',
    # Generator / old repomix artifacts at root
    'build_ai_bundles.py',
    'build_repomix.py',
    'repomix.config.json',
    'pachin_codebase_repomix.md',
    'pachin_codebase_repomix.txt',
    'pachin_codebase_repomix_nosql.md',
    'pachin_codebase_repomix_nosql.txt',
}

# Messenger/bot routing sets
MESSENGER_API_FILES = {
    'central_api/api/bale_payment_api.php',
    'central_api/api/bale_payment_panel.php',
    'central_api/api/bot_activities.php',
    'central_api/api/bot_redirect.php',
    'central_api/api/crm_broadcast.php',
    'central_api/api/messenger_queue.php',
    'central_api/api/messenger_queue_action.php',
    'central_api/api/telegram_broadcast.php',
    'central_api/api/telegram_channels.php',
    'central_api/api/telegram_handler.php',
    'central_api/api/telegram_users.php',
}

MESSENGER_SERVICE_FILES = {
    'central_api/services/BalePaymentService.php',
    'central_api/services/MessengerDebugLogger.php',
    'central_api/services/MessengerQueueService.php',
    'central_api/services/MessengerQueueWorker.php',
    'central_api/services/MessengerService.php',
    'central_api/services/OrderNotificationService.php',
    'central_api/services/TelegramProductService.php',
    'central_api/services/TelegramReferralService.php',
    'central_api/services/TelegramService.php',
}

MASTER_DOCS = [
    'README.md',
    'cursorrules.md',
    'PACHIN_PLATFORM_PHASE0_CHARTER.md',
    'central_api/AI_TOOLS.md',
    'central_api/AI_TOOLS_DETAILED.md',
    'central_api/TOOLS.md',
    'central_api/TOOL_DEFINITIONS.md',
    'central_api/BULK_PRODUCTS_AND_PACHIN_UI.md',
    'central_api/BUGFIX_DUPLICATE_INVOICE_LINES.md',
    'pachin_ui/README.md',
    'pachin_agent/README.md',
    'pachin_agent/دستور ساخت.txt',
    'pachin_agent/داکیومنت/پرینتر/README.md',
]

# ---------------------------------------------------------------------------
# Secret Redaction (Applied ONLY to generated bundle text)
# ---------------------------------------------------------------------------
SENSITIVE_DEFINE_KEYS = (
    'DB_PASS|DB_USER|ATRIA_API_KEY|WOOCOMMERCE_CONSUMER_KEY|WOOCOMMERCE_CONSUMER_SECRET|'
    'WOOCOMMERCE_WEBHOOK_SECRET|LOCAL_AGENT_API_KEY|GOOGLE_SHEET_IMPORTER_API_KEY|'
    'UI_API_KEY|WORDPRESS_PLUGIN_SECRET|GEMINI_API_KEY|TELEGRAM_RELAY_SECRET|'
    'TELEGRAM_BOT_TOKEN|GEMINI_RELAY_SECRET|PROXY_AUTH|BALE_BOT_TOKEN|'
    'EITAA_API_TOKEN|RUBIKA_BOT_TOKEN'
)

RE_DEFINE_SECRET = re.compile(
    rf"(define\(\s*['\"](?:{SENSITIVE_DEFINE_KEYS})['\"]\s*,\s*)(?:getenv\([^)]*\)\s*\?:\s*)?['\"][^'\"]*['\"](\s*\))",
    re.IGNORECASE,
)
RE_PHP_VAR_SECRET = re.compile(
    r"(?<![A-Za-z0-9_])(\$(?:localApiKey|HESABIX_API_KEY|API_KEY|apiKey|api_key|botToken)\s*=\s*)['\"][^'\"]+['\"]",
    re.IGNORECASE,
)
RE_AUTH_HEADER = re.compile(
    r"(Authorization:\s*(?:ApiKey|Bearer)\s+)[A-Za-z0-9_\-\.]+",
    re.IGNORECASE,
)
RE_JSON_SECRET = re.compile(
    r'("(?:ApiKey|ApiKeyForCentral|token|password|secret|ConsumerKey|ConsumerSecret)"\s*:\s*)"[^"]+"',
    re.IGNORECASE,
)
RE_CONNSTR_PASS = re.compile(r"(Password\s*=\s*)[^;\"']+", re.IGNORECASE)
RE_BOT_URL_TOKEN = re.compile(r"(https?://[^/\s]+/bot)[0-9]+:[A-Za-z0-9_\-]+", re.IGNORECASE)
RE_RAW_TOKEN_PREFIXES = re.compile(
    r"\b(?:hsx_[A-Za-z0-9_\-]{10,}|atr_[A-Za-z0-9_\-]{10,}|AIzaSy[A-Za-z0-9_\-]{10,}|"
    r"ghp_[A-Za-z0-9]{10,}|ck_[a-f0-9]{16,}|cs_[a-f0-9]{16,})\b"
)
RE_TOKEN_COMPARE = re.compile(
    r"((?:\$_GET|\$_POST|\$_REQUEST|\$_SERVER|\$_HEADER)\[['\"](?:token|api_key|key|secret)['\"]\]\s*={2,3}\s*)['\"][^'\"]+['\"]",
    re.IGNORECASE,
)


def redact_secrets(text: str, rel_path: str = "") -> str:
    """Mask API keys, DB passwords, tokens, and secrets in bundle output only."""
    text = RE_DEFINE_SECRET.sub(r"\1'[REDACTED]'\2", text)
    text = RE_PHP_VAR_SECRET.sub(r"\1'[REDACTED]'", text)
    text = RE_AUTH_HEADER.sub(r"\1[REDACTED]", text)
    if rel_path.endswith('.json'):
        text = RE_JSON_SECRET.sub(r'\1"[REDACTED]"', text)
        text = RE_CONNSTR_PASS.sub(r"\1[REDACTED]", text)
    text = RE_BOT_URL_TOKEN.sub(r"\1[REDACTED]", text)
    text = RE_RAW_TOKEN_PREFIXES.sub("[REDACTED]", text)
    text = RE_TOKEN_COMPARE.sub(r"\1'[REDACTED]'", text)
    return text


# ---------------------------------------------------------------------------
# File Filtering & Formatting
# ---------------------------------------------------------------------------
def is_excluded(rel_path: str) -> bool:
    if rel_path in EXCLUDE_EXACT_PATHS:
        return True
    parts = rel_path.split('/')
    for part in parts[:-1]:
        if part in EXCLUDE_DIRS or part.startswith('backup_before_'):
            return True
    fname = parts[-1]
    fl = fname.lower()
    if '.min.' in fl or fl.endswith('.bak') or '.bak_' in fl or fl.endswith('.backup'):
        return True
    ext = os.path.splitext(fname)[1].lower()
    if ext in EXCLUDE_EXTENSIONS:
        return True
    if os.path.getsize(ROOT_DIR / rel_path) == 0:
        return True
    return False


def format_file_block(rel_path: str, raw_text: str | None = None) -> str:
    """Format a single file block with original line numbers and collapsed blank lines."""
    if raw_text is None:
        with open(ROOT_DIR / rel_path, 'r', encoding='utf-8-sig', errors='replace') as f:
            raw_text = f.read()

    raw_text = redact_secrets(raw_text, rel_path)
    lines = raw_text.splitlines()

    # Collapse consecutive blank lines while preserving original line numbers!
    out_lines = []
    prev_blank = False
    for idx, line in enumerate(lines, 1):
        stripped = line.strip()
        if not stripped:
            if prev_blank:
                continue
            prev_blank = True
            out_lines.append(f"{idx}:")
        else:
            prev_blank = False
            out_lines.append(f"{idx}: {line}")

    body = "\n".join(out_lines)
    return (
        "================================================================\n"
        f"File: {rel_path}\n"
        "================================================================\n"
        f"{body}\n\n"
    )


def extract_sql_schema(rel_path: str) -> str:
    """Extract only DDL schema statements (CREATE TABLE, ALTER TABLE, keys, indexes) and strip INSERTs."""
    with open(ROOT_DIR / rel_path, 'r', encoding='utf-8-sig', errors='replace') as f:
        lines = f.readlines()

    kept = []
    in_insert = False
    for line in lines:
        s = line.strip()
        up = s.upper()

        if in_insert:
            # MySQL multi-line INSERT ends with ';'
            if s.endswith(';') or up == 'GO':
                in_insert = False
            continue

        if up.startswith('INSERT ') or up.startswith('LOCK TABLES') or up.startswith('UNLOCK TABLES'):
            if up.startswith('INSERT ') and not s.endswith(';'):
                in_insert = True
            continue

        # Skip pure MySQL dump boilerplate comments/settings if desired, keep table comments
        kept.append(line.rstrip('\r\n'))

    return "\n".join(kept)


def split_sql_schema_chunks(rel_path: str, schema_text: str, max_bytes: int) -> list[tuple[str, str]]:
    """If a single extracted SQL schema exceeds max_bytes, split cleanly on table-comment boundaries."""
    block = format_file_block(rel_path, schema_text)
    if len(block.encode('utf-8')) <= max_bytes:
        return [(rel_path, schema_text)]

    # Split on table separators
    sections = re.split(r'(?=^-- -+\r?\n-- Table structure)', schema_text, flags=re.MULTILINE)
    if len(sections) <= 1:
        sections = re.split(r'(?=^(?:DROP TABLE|IF OBJECT_ID|CREATE TABLE))', schema_text, flags=re.MULTILINE)

    chunks = []
    cur_buf = []
    cur_len = 0
    part_idx = 1

    for sec in sections:
        sec_bytes = len(sec.encode('utf-8'))
        if cur_buf and cur_len + sec_bytes > (max_bytes - 4096):
            chunks.append((f"{rel_path} (schema section {part_idx})", "".join(cur_buf)))
            part_idx += 1
            cur_buf = [sec]
            cur_len = sec_bytes
        else:
            cur_buf.append(sec)
            cur_len += sec_bytes

    if cur_buf:
        chunks.append((f"{rel_path} (schema section {part_idx})", "".join(cur_buf)))

    return chunks


# ---------------------------------------------------------------------------
# Tree & Master Index Generation
# ---------------------------------------------------------------------------
def build_tree(paths: list[str]) -> str:
    tree: dict = {}
    for p in paths:
        cur = tree
        for part in p.split('/'):
            cur = cur.setdefault(part, {})

    def render(node: dict, prefix: str = "") -> list[str]:
        out = []
        keys = sorted(node.keys(), key=lambda k: (len(node[k]) == 0, k.lower()))
        for i, k in enumerate(keys):
            last = (i == len(keys) - 1)
            out.append(f"{prefix}{'└── ' if last else '├── '}{k}")
            if node[k]:
                out.extend(render(node[k], prefix + ('    ' if last else '│   ')))
        return out

    return "\n".join(["."] + render(tree))


def write_chunked_bundle(base_name: str, title: str, blocks: list[str]) -> list[tuple[str, int]]:
    """Write blocks into `base_name.txt` or `base_name_partN.txt` strictly <= MAX_BUNDLE_BYTES."""
    header = (
        "================================================================\n"
        f"{title}\n"
        "================================================================\n\n"
    )
    header_bytes = len(header.encode('utf-8'))

    parts: list[list[str]] = []
    cur_part: list[str] = []
    cur_bytes = header_bytes

    for blk in blocks:
        blk_bytes = len(blk.encode('utf-8'))
        if cur_part and (cur_bytes + blk_bytes > MAX_BUNDLE_BYTES):
            parts.append(cur_part)
            cur_part = [blk]
            cur_bytes = header_bytes + blk_bytes
        else:
            cur_part.append(blk)
            cur_bytes += blk_bytes

    if cur_part:
        parts.append(cur_part)

    written: list[tuple[str, int]] = []
    total_parts = len(parts)
    for idx, part_blocks in enumerate(parts, 1):
        if total_parts == 1:
            fname = f"{base_name}.txt"
            part_header = header
        else:
            fname = f"{base_name}_part{idx}.txt"
            part_header = (
                "================================================================\n"
                f"{title} (Part {idx} of {total_parts})\n"
                "================================================================\n\n"
            )
        out_path = OUTPUT_DIR / fname
        content = part_header + "".join(part_blocks)
        with open(out_path, 'w', encoding='utf-8') as f:
            f.write(content)
        written.append((fname, os.path.getsize(out_path)))

    return written


def main():
    if OUTPUT_DIR.exists():
        shutil.rmtree(OUTPUT_DIR)
    OUTPUT_DIR.mkdir(parents=True, exist_ok=True)

    # 1. Discover all eligible project files across allowed scopes
    allowed_roots = {'central_api', 'pachin_ui', 'pachin_agent', 'hesabix', 'database'}
    all_included: list[str] = []

    # Root files
    for f in sorted(os.listdir(ROOT_DIR)):
        fp = ROOT_DIR / f
        if fp.is_file() and f in MASTER_DOCS and not is_excluded(f):
            all_included.append(f)

    for top in sorted(allowed_roots):
        top_path = ROOT_DIR / top
        if not top_path.exists():
            continue
        for root, dirs, files in os.walk(top_path):
            dirs[:] = sorted([d for d in dirs if d not in EXCLUDE_DIRS and not d.startswith('backup_before_')])
            for f in sorted(files):
                rel = os.path.relpath(Path(root) / f, ROOT_DIR).replace('\\', '/')
                if not is_excluded(rel):
                    all_included.append(rel)

    # 2. Route every included file into its exact bundle category
    routes: dict[str, list[str]] = {
        '00_master_index_and_docs': [],
        '01_central_models_and_repos': [],
        '02_central_services': [],
        '02_central_services_price_updater': [],
        '03_central_api': [],
        '04_bots_and_messengers': [],
        '05_pachin_ui': [],
        '05_pachin_ui_snapp': [],
        '06_agent_and_hesabix': [],
        '07_database_schema_only': [],
    }

    master_doc_set = set(MASTER_DOCS)

    for rel in all_included:
        if rel in master_doc_set:
            routes['00_master_index_and_docs'].append(rel)
        elif rel.startswith(('central_api/models/', 'central_api/repositories/')):
            routes['01_central_models_and_repos'].append(rel)
        elif rel in MESSENGER_SERVICE_FILES or rel in MESSENGER_API_FILES or rel.startswith('central_api/doc/'):
            routes['04_bots_and_messengers'].append(rel)
        elif rel.startswith('central_api/services/price_updater/'):
            routes['02_central_services_price_updater'].append(rel)
        elif rel.startswith('central_api/services/'):
            routes['02_central_services'].append(rel)
        elif rel.startswith('central_api/'):
            routes['03_central_api'].append(rel)
        elif rel in ('pachin_ui/snapp.php', 'pachin_ui/snapp_action.php'):
            routes['05_pachin_ui_snapp'].append(rel)
        elif rel.startswith('pachin_ui/'):
            routes['05_pachin_ui'].append(rel)
        elif rel.startswith(('pachin_agent/', 'hesabix/')):
            routes['06_agent_and_hesabix'].append(rel)
        elif rel.startswith('database/') and rel.endswith('.sql'):
            routes['07_database_schema_only'].append(rel)

    # Reverse mapping for master index table
    file_to_bundle = {}
    for bname, flist in routes.items():
        for fp in flist:
            file_to_bundle[fp] = bname

    # 3. Build 00_master_index_and_docs blocks
    tree_str = build_tree(all_included)
    index_rows = ["| # | File Path | Size | Bundle Group |", "|---|-----------|------|--------------|"]
    for i, rel in enumerate(all_included, 1):
        sz_kb = os.path.getsize(ROOT_DIR / rel) / 1024
        index_rows.append(f"| {i} | `{rel}` | {sz_kb:.1f} KB | `{file_to_bundle.get(rel, '-')}` |")

    master_overview_block = (
        "## Project Directory Tree (Cleaned & Active Scope)\n"
        "```\n"
        f"{tree_str}\n"
        "```\n\n"
        "## Complete File Index\n"
        + "\n".join(index_rows)
        + "\n\n"
    )

    all_generated: list[tuple[str, int]] = []

    # Write 00_master_index_and_docs
    blocks_00 = [master_overview_block] + [format_file_block(p) for p in routes['00_master_index_and_docs']]
    all_generated.extend(write_chunked_bundle(
        '00_master_index_and_docs',
        '00 - Pachin Master Index & Architecture Docs (Secrets Redacted)',
        blocks_00,
    ))

    # Write 01..06
    titles = {
        '01_central_models_and_repos': '01 - Central API Models & Repositories',
        '02_central_services': '02 - Central API Core Services',
        '02_central_services_price_updater': '02b - Central API Price Updater Services',
        '03_central_api': '03 - Central API Endpoints, Config, Tools & Workers',
        '04_bots_and_messengers': '04 - Bots & Messengers (Telegram, Bale, Rubika)',
        '05_pachin_ui': '05 - Pachin UI (Active Frontend & Actions)',
        '05_pachin_ui_snapp': '05b - Pachin UI SnappShop Integration',
        '06_agent_and_hesabix': '06 - Pachin Agent (.NET C#) & Hesabix Probes',
    }

    for key, title in titles.items():
        if not routes[key]:
            continue
        blocks = [format_file_block(p) for p in routes[key]]
        all_generated.extend(write_chunked_bundle(key, title, blocks))

    # Write 07_database_schema_only (DDL only, no INSERT INTO)
    sql_blocks: list[str] = []
    for sql_rel in routes['07_database_schema_only']:
        schema_txt = extract_sql_schema(sql_rel)
        for label, chunk_txt in split_sql_schema_chunks(sql_rel, schema_txt, MAX_BUNDLE_BYTES - 8192):
            sql_blocks.append(format_file_block(label, chunk_txt))

    all_generated.extend(write_chunked_bundle(
        '07_database_schema_only',
        '07 - Database Schema Only (DDL: CREATE/ALTER/INDEX, No INSERT Data)',
        sql_blocks,
    ))

    # Summary output
    print(f"Generated {len(all_generated)} bundle files in {OUTPUT_DIR}:")
    for fname, sz in all_generated:
        status = "OK" if sz <= 200 * 1024 else "OVER_200KB!"
        print(f"  {fname:45s}  {sz / 1024:7.2f} KB  [{status}]")


if __name__ == '__main__':
    main()
