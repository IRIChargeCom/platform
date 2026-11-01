import os
import sys
from a2wsgi import ASGIMiddleware

# اضافه کردن مسیر جاری
sys.path.insert(0, os.path.dirname(__file__))

from main import app
application = ASGIMiddleware(app)