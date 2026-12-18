# Chạy chatbot trên Windows

## Chuẩn bị

Cần Python 3.11+, PHP và Node.js trên PATH. Hoàn tất phần cài Laravel, MySQL và Vue trong [README chính](../README.md#yêu-cầu-để-chạy-web-cục-bộ) trước khi cài AI service. Dừng các tiến trình Laravel và Vite đã chạy riêng để trình khởi động có thể dùng các cổng 8000 và 5173.

Từ thư mục gốc dự án:

```powershell
cd AI-service
Copy-Item .env.example .env
python -m venv venv
.\venv\Scripts\python.exe -m pip install -r requirements.txt
cd ..
```

## Cấu hình môi trường

```dotenv
# back-end/.env
AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_TIMEOUT=75
AI_SERVICE_INTERNAL_KEY=<khóa ngẫu nhiên do bạn tạo>
PHP_MAX_EXECUTION_TIME=90

# AI-service/.env
GEMINI_API_KEY=<khóa Gemini của bạn>
GEMINI_TIMEOUT_SECONDS=30
CHAT_TIMEOUT_SECONDS=70
LARAVEL_API_URL=http://127.0.0.1:8000
LARAVEL_API_TIMEOUT=8
AI_SERVICE_INTERNAL_KEY=<cùng khóa với Laravel>
```

Đặt các giá trị trên trước khi khởi động. Giữ `GEMINI_API_KEY` trong `AI-service/.env`. Dùng các thiết lập model từ [`AI-service/.env.example`](../AI-service/.env.example) hoặc chọn model mà tài khoản của bạn có quyền sử dụng. Sau khi đổi cấu hình, khởi động lại các dịch vụ. Nếu Laravel đã cache cấu hình, chạy `php artisan config:clear` trong `back-end` trước khi khởi động.

## Khởi động

Từ thư mục gốc dự án:

```powershell
python scripts/dev_chatbot.py
```

Mở **http://127.0.0.1:5173**. Lệnh này chạy và kiểm tra sẵn sàng của bốn dịch vụ:

| Dịch vụ | Cổng | Vai trò |
|---|---|---|
| Laravel business API | 8000 | Menu, giỏ hàng, đơn hàng, đặt bàn; AI lấy dữ liệu ở đây |
| Laravel chat gateway | 8002 | Nhận `/api/chatbot/*`, chờ AI trả lời |
| AI Service | 8001 | Gemini, công cụ nghiệp vụ |
| Vite frontend | 5173 | Proxy chatbot sang 8002, các API còn lại sang 8000 |

Giữ cửa sổ chạy lệnh; Ctrl+C dừng các tiến trình do lệnh này tạo. Nếu cổng đã có dịch vụ chạy, script dừng và báo cổng bận; không tự dừng tiến trình khác. Log nằm tại `back-end/storage/logs/chatbot-dev-*.log`.

Để khởi động lại bốn dịch vụ, cài `psutil` cho Python bằng `python -m pip install psutil` rồi chạy `python scripts/restart_chatbot.py` từ thư mục gốc. Script dừng các tiến trình nhận diện được là dịch vụ của dự án. Nếu cổng thuộc ứng dụng khác, script báo lỗi trước khi dừng tiến trình.

## Chuỗi model dự phòng

Gemini tính hạn mức free-tier **theo từng model** (`generate_content_free_tier_requests ... model: <tên>`), nên một model hết hạn mức không có nghĩa là cả khóa API hết hạn mức. Vì vậy AI Service thử lần lượt các model trong chuỗi khi gặp:

| Mã lỗi | Ý nghĩa | Hành vi |
|---|---|---|
| 429 | Hết hạn mức của model đó | Thử model tiếp theo; model báo 429 bị bỏ qua trong 15 phút |
| 404 | Model id đã bị thu hồi | Thử model tiếp theo |
| 5xx | Gemini quá tải tạm thời | Thử model tiếp theo |
| 400 / 403 | Request sai hoặc thiếu quyền | Dừng luôn, không thử model khác |

Mỗi lần thử có ngân sách thời gian riêng tính từ `CHAT_TIMEOUT_SECONDS`, nên chuỗi luôn nằm trong hạn của request. Mỗi lần thử tối thiểu 10 giây vì Gemini từ chối deadline ngắn hơn ("Minimum allowed deadline is 10s").

Ngân sách thời gian xuyên suốt: AI 70s < Laravel `AI_SERVICE_TIMEOUT` 75s < PHP `PHP_MAX_EXECUTION_TIME` 90s < Axios chatbot 95s.

Không gọi chat trực tiếp qua cổng business 8000 khi dùng PHP built-in server trên Windows: AI gọi ngược về tiến trình đó sẽ gây vòng chờ. Dùng giao diện qua Vite hoặc gọi gateway 8002 khi kiểm thử API. `php artisan serve` vẫn dùng được riêng cho các API business; chatbot cần đủ các dịch vụ trên.

Stack này dành cho phát triển cục bộ. Gateway `artisan serve` vẫn xử lý tuần tự; nhiều lượt chat đồng thời sẽ xếp hàng. Khi triển khai nhiều người dùng, dùng web server/PHP runtime có khả năng phục vụ đồng thời và cấu hình reverse proxy tương ứng. Không coi bản build tĩnh tự có Vite proxy khi đưa lên production.

## Kiểm thử

```powershell
# Các lệnh sau chạy lần lượt, khi stack đang hoạt động
python scripts/smoke_chatbot.py
php scripts/smoke_chatbot_auth.php --run-local
```

Lệnh đầu tạo/đóng phiên chat và kiểm tra menu, giá, hướng dẫn đặt bàn, khuyến mãi, yêu cầu guest đăng nhập; đồng thời kiểm tra API menu và gửi lại cùng mã tin nhắn. Lệnh thứ hai tạo tài khoản thử riêng, kiểm tra guest đăng nhập giữa phiên, xem giỏ, chuẩn bị thẻ xác nhận, xác nhận hai lần chỉ thêm một món, hủy yêu cầu; sau đó dọn tài khoản, token, phiên và giỏ thử. Không tạo đơn hàng hoặc đặt bàn thật.

Kết quả ghi trong `docs/chatbot-smoke-results.json` và `docs/chatbot-auth-smoke-results.json`, không chứa khóa hoặc token.

Test hồi quy không gọi Gemini thật và không tác động MySQL:

```powershell
cd AI-service
.\venv\Scripts\python.exe -m pytest tests/ -q
cd ..\back-end
.\vendor\bin\phpunit
cd ..\front-end
node --test tests/chatbot.test.mjs
npm.cmd run build-only
```
