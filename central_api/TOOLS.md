در ادامه، کل ابزارهایی که در فایل دادی رو به ۳ دسته‌ی Tool Classification که برای MCP لازم داری تقسیم می‌کنم.

🟢 دسته 1: Read-Only Tools

(فقط خواندنی – AI می‌تواند آزادانه اجرا کند)

این‌ها امن‌اند، دیتایی تغییر نمی‌دهند و برای:

پاسخ به مشتری

گزارش‌گیری

تحلیل
عالی‌اند.

Product / Metadata

Search Products

Search Variants

List Brands

List Models

List Colors

List Categories

List Tags

Get Product Tags

Inventory

Get Stock

List Warehouses

Orders / Sales

List Orders

Get Order Items

List Manual Invoices

Sync / Queue

View Queue

View WC Queue

Telegram

List Channels

List Users

System

Activity Logs

List Users

List Roles

✅ این دسته، MCP-ready مستقیم است
می‌توانی بدون ترس به AI بدهی.

🟡 دسته 2: Controlled Write Tools

(نوشتن کنترل‌شده – AI فقط با Guardrail اجرا کند)

اینجا دیتای واقعی تغییر می‌کند،
ولی می‌شود ایمن‌سازی کرد (محدودیت، شرط، تأیید).

Product / Metadata

Create Product

Create Brand

Create Model

Create Color

Sync Product Tags

Generate Description

Inventory

Update Stock

Adjust Stock (با reason)

Orders

Create Invoice

Approve Invoice

Receive Webhook (از کانال خارجی)

Sync / Queue

Enqueue Task

Update Sync Status

Retry Item

Delete Queue Item

Manage WC Queue

Telegram

Broadcast Product

System

Clear Logs (با محدودیت)

📌 نکته مهم MCP
اینا نباید مستقیم expose بشن.
باید تبدیل بشن به ابزارهایی مثل:

adjust_inventory_safe

create_invoice_draft

approve_invoice_with_confirmation

🔴 دسته 3: Dangerous / Human-in-the-Loop

(خطرناک – فقط اپراتور انسانی)

این‌ها اگر AI اشتباه اجرا کند، فاجعه عملیاتی می‌سازد.

Product

Import Products Batch

Delete Variant

Update Prices (Bulk)

Inventory

Clear Queue (Data Loss)

System / Security

User Actions (create / delete / login)

Manage Roles (create / update / delete)

⛔ این‌ها اصلاً MCP Tool نمی‌شوند
AI فقط می‌تواند:

پیشنهاد بده

توضیح بده

هشدار بده