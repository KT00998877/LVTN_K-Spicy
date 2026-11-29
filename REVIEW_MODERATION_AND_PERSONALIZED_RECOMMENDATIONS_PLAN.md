# Kế hoạch triển khai quản lý đánh giá và gợi ý món cá nhân hóa

Tài liệu này đặc tả hai chức năng mới cho K-Spicy. Giao diện quản lý đánh giá chạy trên web Vue. Gợi ý món dùng chung API Laravel cho web Vue và app Flutter. Chỉ phần phân loại nội dung đánh giá cần huấn luyện mô hình ở phiên bản đầu.

## 1. Phạm vi và thứ tự bàn giao

| Mốc | Công việc | Điều kiện hoàn thành |
| --- | --- | --- |
| 1 | Rà dữ liệu và xây màn hình **Đánh giá món** | Quản lý lọc, xem, ẩn và hiện lại đánh giá. Có báo cáo thống kê dữ liệu và hướng dẫn gán nhãn. |
| 2 | Tạo API gợi ý và tích hợp trang chủ Vue, sau đó Flutter | Hai tài khoản có khẩu vị khác nhau nhận kết quả phù hợp. Khách mới thấy món bán chạy. Món hết hàng được loại khỏi danh sách. |
| 3 | Huấn luyện, đánh giá và tích hợp mô hình lọc | Có kết quả so sánh trên tập thử giữ riêng. Quản lý mở được danh sách **Cần kiểm tra** và lưu quyết định. |
| 4 | Kiểm tra tích hợp và chuẩn bị demo | Chạy ca kiểm thử quyền truy cập, dữ liệu cũ, lỗi dịch vụ và luồng khách–quản lý trên môi trường demo. |

Có thể gán nhãn đánh giá trong lúc xây chức năng gợi ý món. Kết quả rà soát ở mốc 1 quyết định có thể đo chất lượng mô hình trên dữ liệu thật hay mới trình diễn được bằng dữ liệu minh họa.

## 2. Quản lý đánh giá món và phát hiện nội dung cần kiểm tra

### 2.1. Kiểm tra hiện trạng và tạo màn hình quản lý

1. Thống kê tổng số đánh giá, số có bình luận, số chỉ có sao hoặc ảnh, phân bố số sao và số bản ghi đã ẩn. Thống kê trên môi trường có dữ liệu dùng cho đồ án. Kiểm tra một mẫu bình luận để tìm ví dụ spam, quảng cáo, xúc phạm và phàn nàn hợp lệ.
2. Tạo mục **Đánh giá món** trong thanh điều hướng quản lý. Dùng `GET /api/reviews` hiện có để phân trang phía máy chủ. Bổ sung bộ lọc theo món và số sao, đồng thời dùng lại bộ lọc hiển thị. Bảng hiển thị món, số sao, trích đoạn nội dung, thời điểm gửi và trạng thái. Mở chi tiết để xem nội dung đầy đủ và ảnh nếu có.
3. Giữ thao tác **Ẩn đánh giá** và **Hiện lại** qua `PATCH /api/reviews/{id}/hide`. Hiển thị kết quả thao tác tại hàng vừa cập nhật và giữ bộ lọc đang chọn. Phân quyền `MANAGER` ở router Vue và API Laravel.

[API đánh giá hiện có](back-end/routes/api.php#L64) · [Xử lý đánh giá phía Laravel](back-end/app/Http/Controllers/Api/ReviewController.php#L194) · [Thanh điều hướng quản lý](front-end/src/components/staff/StaffSidebar.vue)

### 2.2. Chuẩn bị và gán nhãn dữ liệu

| Nhãn | Quy tắc | Ví dụ minh họa |
| --- | --- | --- |
| `VALID` | Nhận xét về món hoặc trải nghiệm, kể cả chê, phàn nàn mạnh hoặc chấm 1 sao | “Mì nguội, giao thiếu topping. Lần sau quán kiểm tra kỹ giúp.” |
| `NEEDS_REVIEW` | Nội dung spam, quảng cáo rác hoặc lời lẽ công kích cá nhân | “Nhắn vào tài khoản này để nhận quà, bấm link khuyến mãi...” |

1. Trích xuất bình luận đã bỏ thông tin liên hệ và định danh. Dùng mã mẫu và mã nhóm ẩn danh để đối chiếu và chia tập. Giữ cột nguồn `thực` hoặc `minh họa`. Số sao dùng để chọn mẫu đa dạng và lọc trên UI. Đầu vào mô hình chỉ gồm văn bản.
2. Gán nhãn thủ công theo quy tắc trên. Ghi lý do ngắn cho các ca khó. Một người khác rà lại các ca bất đồng trước khi chốt nhãn. Đánh giá chỉ có sao hoặc ảnh đi qua quy trình xem thủ công thông thường.
3. Bao phủ tiếng Việt có dấu, không dấu, viết tắt, lỗi chính tả và nội dung hợp lệ chứa từ dễ bị gắn cờ. Gom các câu trùng hoặc gần trùng vào cùng một nhóm trước khi chia tập. Dữ liệu minh họa dùng để chạy thử hoặc bổ sung tập huấn luyện và có báo cáo riêng. `is_hidden` chỉ dùng để tìm mẫu cần rà soát vì quyết định ẩn trước đây có thể có nhiều lý do.
4. Tách tập huấn luyện, xác thực và kiểm thử trước khi chọn mô hình. Bảo đảm có đủ mẫu của cả hai nhãn cho từng tập và giữ cùng một nhóm trùng lặp trong một tập. Dùng tập xác thực chọn ngưỡng và tập kiểm thử giữ riêng để báo cáo kết quả sau khi chốt cấu hình. Nếu tập thực thiếu mẫu dương để kết luận, ghi số lượng thực tế và tiếp tục thu thập nhãn.

### 2.3. Huấn luyện và đánh giá mô hình Python

1. Tạo script huấn luyện trong `AI-SERVICE` để đọc bộ dữ liệu đã gán nhãn và nhận đường dẫn xuất mô hình. Tiền xử lý thống nhất giữa lúc huấn luyện và dự đoán bằng chuẩn hóa Unicode, chữ thường và khoảng trắng. Giữ dấu tiếng Việt, có mẫu riêng cho cách viết không dấu. Che URL và thông tin liên hệ bằng ký hiệu thống nhất nếu xuất hiện trong dữ liệu.
2. Chạy bộ từ khóa đơn giản làm mốc. Huấn luyện `Pipeline(TfidfVectorizer, LogisticRegression)`. Cấu hình khởi điểm dùng `analyzer="char_wb"` và cụm 3–5 ký tự. Fit bộ vector hóa trên tập huấn luyện. Thử trọng số lớp trên tập xác thực nếu mẫu `NEEDS_REVIEW` ít hơn đáng kể.
3. Chọn ngưỡng theo khả năng đọc hàng chờ của quản lý. So sánh hai phương án bằng precision, recall, F1 và ma trận nhầm lẫn cho nhãn `NEEDS_REVIEW`. Kiểm tra riêng phàn nàn 1 sao hợp lệ và câu không dấu. Báo cả số mẫu từng lớp. Dùng mô hình cho hàng chờ khi tập thử giữ riêng cho thấy mô hình tìm được nhiều vi phạm hơn với cùng số lượt quản lý phải đọc. Nếu chưa có đủ bằng chứng, giao màn hình duyệt thủ công và giữ mô hình ở chế độ thử nghiệm.
4. Xuất pipeline cùng phiên bản, ngưỡng, cấu hình tiền xử lý, phiên bản thư viện và báo cáo đánh giá. Chạy được lại bằng cùng bộ dữ liệu và seed chia tập. Lưu tệp mô hình trong môi trường triển khai từ nguồn nội bộ đã kiểm soát. Giữ bộ bình luận gốc trong nơi lưu dữ liệu dự án có quyền truy cập phù hợp.

[Tài liệu TF-IDF](https://scikit-learn.org/stable/modules/generated/sklearn.feature_extraction.text.TfidfVectorizer.html) · [Tài liệu Logistic Regression](https://scikit-learn.org/stable/modules/generated/sklearn.linear_model.LogisticRegression.html)

### 2.4. Tích hợp Laravel, FastAPI và hàng chờ quản lý

| Thành phần | Hợp đồng đề xuất |
| --- | --- |
| FastAPI nội bộ | `POST /api/v1/review-moderation/predict` nhận `text`, trả `score`, `label`, `model_version`. Dùng xác thực nội bộ hiện có. Chỉ gửi nội dung đã xử lý, không kèm thông tin tài khoản. |
| Kết quả trong Laravel | Lưu một bản ghi theo `review_id` gồm dấu vân tay nội dung, trạng thái chấm, `score`, `model_version` và thời điểm chấm. Lưu xác nhận của quản lý cùng người và thời điểm xác nhận. Các trường này chỉ xuất hiện trong API quản lý. |
| Danh sách quản lý | Mở rộng `GET /api/reviews` với bộ lọc `needs_review`. Hàng chờ gồm đánh giá đã được gắn cờ và chưa có quyết định cho phiên bản nội dung hiện tại. Sắp điểm giảm dần, dùng ID để ổn định thứ tự khi đồng điểm. |
| Xác nhận của quản lý | Thêm `PATCH /api/reviews/{id}/moderation` cho **Giữ đánh giá** hoặc **Ẩn vì vi phạm**. Gắn quyết định với nội dung đang hiển thị. Dùng lại logic cập nhật hiển thị trong luồng ẩn hiện và lưu quyết định cùng giao dịch. |

1. Thêm job chấm điểm chạy sau khi giao dịch tạo hoặc sửa bình luận đã commit. Job lấy nội dung mới nhất, gọi FastAPI với timeout và thử lại có giới hạn. Giữ luồng khách gửi đánh giá phản hồi ngay theo nghiệp vụ hiện có. Tắt hoặc bật mô hình bằng cấu hình triển khai.
2. Khi ghi điểm, so dấu vân tay nội dung và phiên bản mô hình với phiên cần chấm hiện tại trong cùng giao dịch cập nhật. Bỏ kết quả đến muộn nếu khách đã sửa hoặc xóa đánh giá, hoặc mô hình đã đổi phiên bản. Ghi theo khóa `review_id` để chạy lại job không sinh bản ghi trùng. Nếu bình luận đổi, đánh dấu kết quả cũ đã lỗi thời và chuyển về **Chờ phân tích**. Nếu quản lý đang mở phiên bản cũ, yêu cầu tải lại trước khi xác nhận.
3. Nếu thiếu mô hình, FastAPI lỗi hoặc hết lượt thử lại, đánh dấu **Chưa phân tích được**. Quản lý vẫn lọc và duyệt thủ công. Điểm mô hình chỉ điều phối hàng chờ, còn quyền thay đổi hiển thị thuộc về quản lý. Lệnh chấm lại theo lô dùng cho đánh giá cũ có bình luận và khi đổi phiên bản mô hình. Khi chỉ đổi phiên bản mô hình, giữ quyết định đã có cho cùng nội dung.
4. Trong Vue, hiển thị số sao, trạng thái hiển thị và trạng thái phân tích riêng để quản lý biết cần kiểm tra gì. Sau quyết định, cập nhật hàng đã duyệt và số lượng còn lại. Dùng thông báo văn bản cho trạng thái chờ, lỗi và thành công.

[Đăng ký router FastAPI](AI-SERVICE/app.py#L112) · [Xác thực nội bộ FastAPI](AI-SERVICE/api/dependencies.py) · [Cấu hình hàng đợi Laravel](back-end/config/queue.php)

### 2.5. Tiêu chí nghiệm thu

- [ ] Quản lý xem, lọc, phân trang, ẩn và hiện lại đánh giá. Khách và vai trò nhân viên khác không gọi được API kiểm duyệt.
- [ ] Đánh giá minh họa được gắn cờ vào đúng hàng chờ, quyết định của quản lý cập nhật đúng danh sách. Phản hồi 1 sao hợp lệ vẫn có thể hiển thị và được tìm qua bộ lọc sao.
- [ ] Sửa nội dung trong lúc job chạy không ghi nhầm điểm sang nội dung mới. Hai lượt chạy cùng nội dung chỉ cập nhật một bản ghi. Xóa đánh giá trong lúc chấm không để lại kết quả rác.
- [ ] Tắt dịch vụ AI rồi gửi đánh giá. Khách vẫn nhận phản hồi từ ứng dụng và quản lý vẫn duyệt thủ công được. Sau khi dịch vụ trở lại, chạy lại ca chưa chấm thành công.
- [ ] Có báo cáo mô hình, mốc từ khóa, số mẫu theo nguồn, số mẫu theo nhãn và quyết định sử dụng mô hình dựa trên kết quả thực đo.

## 3. Gợi ý món theo từng cá nhân

### 3.1. Chuẩn bị dữ liệu và ứng viên

1. Thống kê số khách có 0, 1 và từ 2 đơn hoàn tất trở lên, số khách có món yêu thích và số dòng đơn có `spicy_level_override`. Ghi số món đang bán và kiểm tra có đủ hai hồ sơ khác nhau để demo. Nếu phải tạo khách mẫu, dùng tài khoản và đơn demo có lịch sử khác nhau.
2. Với mỗi khách đăng nhập, lấy các dòng món trong 30 đơn hoàn tất gần nhất, xếp theo `completed_at`, và danh sách yêu thích. Bỏ dòng đã hủy. Dùng giá đơn vị đã mua, danh mục món và `spicy_level_override` nếu có. Khi đơn cũ thiếu cấp cay đã chọn, dùng cấp mặc định của món. Các giá trị thiếu khác bỏ khỏi phần điểm tương ứng. Chỉ lấy lịch sử của khách được xác thực qua Sanctum.
3. Lấy ứng viên từ danh mục và món đang hoạt động. Loại topping bán kèm. Dùng `MenuAvailabilityService` để loại món hết hoặc thiếu nguyên liệu và `FlashSaleService` để lấy giá bán hiện hành. Với món có thể tùy chỉnh cấp cay, dùng các mức thực sự được phép chọn để so khớp. Với món cấp cay cố định, dùng cấp mặc định.

[Dữ liệu món trong đơn](back-end/app/Models/OrderItem.php) · [Danh sách yêu thích và dữ liệu thực đơn](back-end/app/Services/MenuService.php) · [Kiểm tra tình trạng bán](back-end/app/Services/MenuAvailabilityService.php) · [Tính giá flash sale](back-end/app/Services/FlashSaleService.php)

### 3.2. Xếp hạng và giải thích gợi ý

1. Tạo dịch vụ gợi ý trong Laravel. Mỗi lần mua hợp lệ hoặc lưu yêu thích đóng góp vào hồ sơ khẩu vị. Bản đầu dùng trọng số mua `1`, cộng thêm `1` cho lượt mua trong 30 ngày gần nhất, và trọng số yêu thích `2`. Mỗi món tính một lần trong một đơn để số suất mua chung một lượt ít chi phối khẩu vị.
2. Với mỗi ứng viên, so với từng tín hiệu bằng điểm dưới đây, rồi lấy trung bình có trọng số theo bước 1. Khi thiếu một thuộc tính, chuẩn hóa theo tổng trọng số của các thuộc tính còn dùng được. Các trọng số dưới đây là cấu hình thử nghiệm để so với mốc bán chạy và hiệu chỉnh trên tập xác thực.

   | Tín hiệu | Điểm tối đa | Cách tính khởi điểm |
   | --- | --- | --- |
   | Danh mục | 50 | Cùng danh mục được 50 điểm. |
   | Cấp cay | 30 | Cùng cấp được 30 điểm, lệch một cấp được 15. Áp dụng khi cả hai món có thông tin cấp cay có nghĩa. |
   | Giá | 20 | Giá hiện hành nằm trong khoảng ±25% giá tham chiếu được 20 điểm. Với món yêu thích chưa mua, dùng giá hiện hành của món đó làm tham chiếu. |

3. Sắp xếp giảm dần theo điểm, dùng doanh số hợp lệ gần đây rồi ID món để phân hạng khi đồng điểm. Lấy tối đa 6 món khác nhau còn bán có điểm dương. Có thể giữ món khách từng mua và gợi ý thêm món mới cùng khẩu vị. Trả lý do dựa trên tín hiệu thực, chẳng hạn *“Món bạn từng lưu”* hoặc *“Cùng cấp cay bạn thường chọn”*. Khi không có tín hiệu sở thích hoặc mọi ứng viên đều có điểm 0, dùng xếp hạng bán chạy từ các dòng món hợp lệ trong đơn hoàn tất trong 90 ngày gần đây. Nếu chưa có đủ món có doanh số, bổ sung từ danh sách món bán chạy do quản lý đánh dấu sau khi lọc tình trạng bán.
4. Bản đầu dùng điểm tính từ dữ liệu hiện có cho mỗi lần tải. Rà số truy vấn ở dữ liệu demo, lấy lịch sử và ứng viên theo lô, rồi giới hạn dữ liệu trước khi xếp hạng. Tình trạng bán được kiểm tra lúc trả kết quả. Luồng giỏ vẫn kiểm tra lại khả năng đặt nếu món vừa hết.

[Content-based filtering](https://developers.google.com/machine-learning/recommendation/content-based/basics)

### 3.3. API và tích hợp Vue, Flutter

1. Thêm `GET /api/menu/recommendations` trong nhóm thực đơn, yêu cầu Sanctum. Khai báo tuyến trước `/api/menu/{slug}`. Lấy khách từ phiên đăng nhập. Trả `mode` là `personalized` hoặc `popular` và `items` theo định dạng thẻ món hiện có, có thêm `reason` khi cá nhân hóa. Trả `items: []` khi không còn ứng viên phù hợp.
2. Trong Vue, gọi endpoint sau khi có phiên đăng nhập ở trang chủ. Thêm khu vực **Gợi ý cho bạn**, dùng lại thẻ món và điều hướng sang chi tiết món. Khi `mode` là `popular`, hiển thị danh sách trả về dưới tiêu đề **Món bán chạy** một lần trên trang. Khi API gợi ý lỗi hoặc khách chưa đăng nhập, dùng dữ liệu món bán chạy công khai hiện có và lọc món còn bán. Đổi tài khoản hoặc đăng xuất phải xóa dữ liệu gợi ý trong phiên cũ và bỏ phản hồi đến muộn của phiên đó.
3. Trong Flutter, dùng cùng hợp đồng API và thẻ món đang có. Đồng bộ các trường hợp tải, lỗi, danh sách trống và đổi tài khoản với web. Khi mở lại trang chủ sau khi đặt hàng hoặc đổi danh sách yêu thích, tải lại gợi ý để đọc tín hiệu mới.

[API thực đơn](back-end/routes/api.php#L140) · [Trang chủ Vue](front-end/src/views/HomeView.vue) · [Trang chủ Flutter](mobile/lib/features/home/presentation/customer_home_content.dart)

### 3.4. Đánh giá và tiêu chí nghiệm thu

1. Chia đơn theo một mốc thời gian chung. Tạo hồ sơ và tính doanh số từ dữ liệu sẵn có trước mốc, rồi dùng đơn hoàn tất sau mốc làm kết quả cần dự đoán. Nếu chỉ có danh sách yêu thích hiện tại, dùng các lượt lưu xác định được thuộc giai đoạn trước mốc hoặc đo bằng lịch sử mua riêng. Dùng chung tập ứng viên và quy tắc khả dụng cho hai phương án. Nếu thiếu ảnh chụp tình trạng tồn kho trong quá khứ, ghi giới hạn đó khi đọc kết quả.
2. So với mốc **6 món bán chạy** bằng `Hit Rate@6`, tỷ lệ khách có ít nhất một món trong đơn sau mốc xuất hiện ở 6 gợi ý. Báo số khách hoặc số lượt dự đoán và kết quả riêng cho nhóm ít lịch sử. Đo thêm trên món khách chưa từng mua nếu tập đủ lớn để xem hệ thống giúp khám phá món mới đến đâu. Chốt cấu hình trước khi đo trên tập giữ riêng.
3. Chạy các ca chức năng dưới đây. Nếu dữ liệu còn thưa, dùng kịch bản minh họa để nghiệm thu tính năng và ghi số mẫu trong báo cáo thực nghiệm.

- [ ] Hai khách demo có lịch sử hoặc món yêu thích khác nhau nhận danh sách và lý do khác nhau phù hợp với hồ sơ.
- [ ] Khách mới hoặc khách vãng lai thấy món bán chạy. Khi hết ứng viên, trang chủ vẫn hoạt động bình thường.
- [ ] Đơn hoặc dòng món bị hủy không đóng góp vào điểm. Món ngừng bán, hết nguyên liệu hoặc chỉ là topping không xuất hiện.
- [ ] Flash sale đổi giá thì điểm giá dùng giá mới. Cấp cay khách chọn trong đơn được ưu tiên khi có dữ liệu.
- [ ] Vue và Flutter trả cùng thứ tự với cùng tài khoản và tập dữ liệu. Đổi tài khoản không lộ gợi ý từ phiên trước.
- [ ] Báo cáo nêu `Hit Rate@6` của hai phương án, số mẫu, mốc chia và giới hạn của dữ liệu.

[Đánh giá theo trục thời gian](https://arxiv.org/abs/2010.11060)

## 4. Kiểm tra tích hợp và trình diễn

| Phần | Kiểm tra khi triển khai |
| --- | --- |
| Laravel | Chạy `php artisan test` trong `back-end` cho bộ test liên quan đến đánh giá, quyền truy cập, hàng đợi và gợi ý. Dùng HTTP fake để kiểm tra timeout và thử lại. |
| Python | Chạy `python -m pytest` trong `AI-SERVICE` cho tiền xử lý, endpoint dự đoán và trường hợp mô hình chưa tải được. Chạy lại script huấn luyện với seed đã ghi và đối chiếu báo cáo. |
| Vue | Chạy `npm test` và `npm run build` trong `front-end`. Kiểm tra trực tiếp bộ lọc, bàn phím, cập nhật trạng thái và đăng xuất. |
| Flutter | Chạy `flutter analyze` và `flutter test` trong `mobile`. Kiểm tra trên app với khách mới và hai tài khoản đã có lịch sử. |

1. **Demo kiểm duyệt.** Khách gửi một phàn nàn hợp lệ và một bình luận minh họa vi phạm ở hai món đủ điều kiện đánh giá. Quản lý mở hàng chờ, đọc nội dung, ẩn đánh giá vi phạm và kiểm tra kết quả trên trang món. Có thể hiện lại để minh họa quyền kiểm soát.
2. **Demo cá nhân hóa.** Mở hai tài khoản có thói quen mua khác nhau, đối chiếu món và lý do hiển thị. Đánh dấu một món vừa hết hàng rồi tải lại. Mở tài khoản mới để kiểm tra mục món bán chạy.
3. **Bàn giao.** Ghi hướng dẫn chạy migration, worker hàng đợi và dịch vụ Python cho môi trường demo. Kèm phiên bản mô hình, báo cáo đo, bộ dữ liệu minh họa có ghi nguồn và cách chạy lại kịch bản. Thực hiện tắt AI một lần để xác nhận màn hình quản lý vẫn dùng được trước khi bàn giao.
