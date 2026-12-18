# Hệ thống quản lý nhà hàng Mì Cay

Dự án luận văn về quản lý nhà hàng, gồm website cho khách hàng và nhân viên, ứng dụng Flutter cho khách hàng và người giao hàng, Laravel API dùng chung và dịch vụ chatbot AI tùy chọn.

## Tính năng nổi bật

- **Khách hàng:** xem thực đơn, đặt bàn, đặt món, thanh toán qua VNPay và theo dõi giao hàng.
- **Vận hành nhà hàng:** tiếp nhận đơn tại quầy, chuyển món xuống bếp, quản lý tồn kho, phân công giao hàng và xem báo cáo doanh thu.
- **Chatbot:** dùng Gemini và dữ liệu nhà hàng để tư vấn thực đơn, trả lời câu hỏi thường gặp và hỗ trợ đặt món.

![Kiến trúc hệ thống gồm Vue và Flutter kết nối Laravel, MySQL và dịch vụ chatbot FastAPI](docs/architecture.png)

[Luồng đặt món trực tuyến](docs/order-flow.png) · [Luồng xử lý chatbot](so-do-luong-chatbot.png)

## Cấu trúc dự án

| Thư mục | Thành phần |
| --- | --- |
| [`back-end/`](back-end/) | Laravel 13, API, xác thực, cơ sở dữ liệu và nghiệp vụ nhà hàng |
| [`front-end/`](front-end/) | Vue 3, TypeScript, Vite; giao diện khách hàng và nhân viên |
| [`mobile/`](mobile/) | Ứng dụng Flutter |
| [`AI-service/`](AI-service/) | FastAPI và chatbot Gemini |
| [`docs/`](docs/) | Sơ đồ kiến trúc, luồng đặt món và hướng dẫn chạy chatbot |

## Yêu cầu để chạy web cục bộ

- PHP 8.3+, Composer và các extension PHP mà Composer yêu cầu.
- MySQL và một database đã tạo cho dự án.
- Node.js `^22.18.0` hoặc `>=24.12.0` và npm.
- Flutter SDK nếu chạy ứng dụng mobile; Python 3.11+ nếu chạy chatbot.

Các lệnh dưới đây dùng PowerShell, bắt đầu tại thư mục gốc repository. Mỗi dịch vụ chạy trong một cửa sổ terminal riêng.

### 1. Cấu hình và chạy Laravel API

```powershell
cd back-end
composer install
Copy-Item .env.example .env
```

Sửa `back-end/.env` cho đúng MySQL (`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`). Sau đó:

```powershell
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan storage:link
php artisan serve --host=127.0.0.1 --port=8000
```

`db:seed` tạo dữ liệu và tài khoản mẫu; chỉ chạy khi bạn muốn nạp dữ liệu này vào database đang cấu hình. API chạy tại `http://127.0.0.1:8000/api`.

### 2. Chạy giao diện web

```powershell
cd front-end
npm ci
npm run dev
```

Mở `http://127.0.0.1:5173`. Trong chế độ phát triển, Vite chuyển `/api` và `/storage` tới Laravel ở cổng 8000. Chatbot dùng gateway riêng ở cổng 8002 khi được bật; xem phần dưới.

## Ứng dụng mobile

Trong `mobile/`, sao chép `.env.example` thành `.env` và đặt URL API phù hợp với thiết bị. Android Emulator dùng `http://10.0.2.2:8000/api`; điện thoại thật dùng địa chỉ LAN của máy chạy Laravel. Sau đó chạy:

```powershell
cd mobile
flutter pub get
flutter run
```

Xem [hướng dẫn mobile](mobile/README.md) để biết thêm về thiết bị và kiểm thử.

## Chatbot AI (tùy chọn)

Chatbot cần Python 3.11+, Gemini API key và một khóa nội bộ dùng chung giữa Laravel và AI service. [Hướng dẫn chạy chatbot trên Windows](docs/CHATBOT_LOCAL_RUN.md) có các bước cài dependency, cấu hình `.env` và khởi động bốn dịch vụ bằng `python scripts/dev_chatbot.py`.

Khi dùng PHP development server, gửi yêu cầu chatbot qua Vite hoặc gateway 8002 để AI service có thể gọi ngược về API ở cổng 8000.

## Kiểm thử

```powershell
# Chạy trong back-end/
php artisan test

# Chạy trong front-end/
npm test
npm run build

# Chạy trong mobile/
flutter analyze
flutter test
```

Các bài kiểm thử chatbot và điều kiện chạy được mô tả trong [tài liệu chatbot](docs/CHATBOT_LOCAL_RUN.md).

> Không commit file `.env` hoặc khóa API. Tích hợp VNPay, Gemini và thông báo thời gian thực cần cấu hình thêm theo các biến môi trường tương ứng trước khi sử dụng.
