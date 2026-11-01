from fastapi import FastAPI
from mcp.server import Server
from mcp.server.sse import SseServerTransport
from starlette.requests import Request

# ۱. ایجاد سرور MCP
mcp_server = Server("Vianza-Manager")

# ۲. تعریف یک ابزار (Tool) ساده برای تست
@mcp_server.list_tools()
async def list_tools():
    return [
        {
            "name": "check_vianza_stock",
            "description": "بررسی موجودی کالا در سیستم ویانزا",
            "inputSchema": {
                "type": "object",
                "properties": {
                    "sku": {"type": "string", "description": "کد محصول"}
                },
                "required": ["sku"]
            }
        }
    ]

@mcp_server.call_tool()
async def call_tool(name: str, arguments: dict):
    if name == "check_vianza_stock":
        sku = arguments.get("sku", "unknown")
        # اینجا بعداً کد اتصال به دیتابیس SQL Server را می‌نویسیم
        return [
            {
                "type": "text",
                "text": f"موجودی محصول با کد {sku} در انبار ویانزا ۱۰ عدد می‌باشد."
            }
        ]
    raise ValueError(f"Tool not found: {name}")

# ۳. راه‌اندازی FastAPI و پل ارتباطی SSE
app = FastAPI()
sse = SseServerTransport("/messages")

@app.get("/sse")
async def handle_sse(request: Request):
    async with sse.connect_sse(
        request.scope, request.receive, request._send
    ) as (read_stream, write_stream):
        await mcp_server.run(
            read_stream,
            write_stream,
            mcp_server.create_initialization_options()
        )

@app.post("/messages")
async def handle_messages(request: Request):
    await sse.handle_post_message(request.scope, request.receive, request._send)