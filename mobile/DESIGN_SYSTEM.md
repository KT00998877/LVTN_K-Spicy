# Giao diện khách hàng mobile

Chi tiết đơn hàng dùng màu chữ và đường viền theo chế độ sáng/tối để giữ độ tương phản. Món yêu thích mở từ trang tài khoản; khách có thể lưu hoặc bỏ lưu tại chi tiết món. Blog khuyến mãi xuất hiện trên trang chủ, dẫn tới danh sách phân trang và nội dung bài viết.

Ứng dụng Flutter dùng các token trong `lib/app/theme.dart`: nền kem, điểm nhấn đỏ cay, chữ than và font Be Vietnam Pro. Trang chủ khách hàng giữ nhịp nội dung của web; các tác vụ mua hàng và đặt bàn dùng màn hình hoặc sheet riêng.

Chatbot là tác vụ của khách hàng, mở từ nút “Trợ lý” trong shell khách hàng. Màn chat dùng AppBar, vùng hội thoại cuộn, câu hỏi gợi ý, ô nhập có nhãn, trạng thái tải/lỗi và thẻ xác nhận thao tác. Nút xác nhận và hủy đều hiển thị; thao tác ghi chỉ chạy sau khi khách bấm xác nhận. Dùng màu và khoảng cách từ `AppColors` và `AppSpacing`; giữ vùng nhập trong `SafeArea` để bàn phím không che điều khiển.

Các màn hình hoặc thành phần khách hàng thêm sau này nên dùng lại token, nhãn tiếng Việt rõ nghĩa và kích thước chạm tối thiểu 48 dp.

## Đăng nhập

Khách hàng và shipper dùng chung biểu mẫu email hoặc số điện thoại và mật khẩu. Sau khi xác thực, vai trò do API trả về đưa khách hàng đến trang chủ và shipper đến màn giao hàng. Biểu mẫu cuộn khi bàn phím mở và hiển thị lỗi ngay trên màn đăng nhập.

## Giao diện sáng và tối

Giỏ hàng dùng màu nền, thẻ, đường viền và chữ theo `AppTheme` ở cả màn giỏ trong tab và màn giỏ độc lập. Nút mặt trời/mặt trăng trên thanh đầu trang mở lựa chọn giao diện đã lưu.

## Giỏ hàng và combo

Mỗi món thường có ô chọn riêng. Mì và nước thuộc combo nằm trong cùng một nhóm với một ô chọn, giá combo, mức tiết kiệm và lời nhắc không đổi số lượng riêng từng món. Chỉ được xóa cả nhóm combo. Thanh cuối màn hình hiển thị số món đã chọn và tạm tính theo lựa chọn; nút đặt món tắt khi chưa chọn món. Trang xác nhận, voucher và báo giá chỉ dùng các món đã chọn. Đặt hàng xong, các món chưa chọn còn trong giỏ.

- Mặc định theo giao diện hệ thống. Nút hình mặt trời hoặc mặt trăng trên màn đăng nhập, Tài khoản và Shipper cho phép chọn Theo hệ thống, Sáng hoặc Tối; lựa chọn được lưu trên thiết bị.
- Nền, thẻ, điều hướng, ô nhập và chữ lấy từ `AppTheme`/`ColorScheme`. Thành phần mới dùng `AppTheme.background`, `surface`, `ink`, `mutedText` và `border` thay cho màu sáng cố định.

## Thanh toán

Đơn đặt trên ứng dụng giao tận nơi. Khách nhập địa chỉ và ghim vị trí trên bản đồ để xem phí giao hàng trước khi xác nhận đơn.

## Đặt bàn

Phiếu sau khi gửi yêu cầu đặt bàn nằm trong vùng an toàn của màn hình. Khi thiếu chiều cao, khách có thể cuộn phiếu để đọc thông tin và đến hai nút điều hướng. Nhãn và giá trị tự xuống dòng trên màn hình hẹp hoặc khi tăng cỡ chữ.

## Thông báo khách hàng

Chuông 48 dp ở đầu trang chủ hiển thị số thông báo chưa đọc và mở màn danh sách. Khi khách đang ở trang chủ, thông báo mới có thể hiện thêm một lời nhắc ngắn với nút Xem. Thẻ thông báo ghi rõ trạng thái chưa đọc, tên ưu đãi hoặc cập nhật đặt bàn và hành động tương ứng. Flash Sale và combo mở thực đơn đã lọc. Ưu đãi có mã cho phép sao chép mã trước khi mở giỏ hàng. Phản hồi đặt bàn mở lịch sử đặt bàn trong app.

## Flash Sale

Trang chủ và Thực đơn chưa lọc dùng chung thẻ nền `AppColors.brandDark` với giá giảm màu vàng, giá gốc gạch ngang và thanh thời gian còn lại. Mỗi thẻ có nút Xem món tối thiểu 48 dp. Khu vực cuộn cùng nội dung và tự ẩn khi không còn ưu đãi đang diễn ra.

## Ưu đãi nổi bật

Trang chủ hiển thị từng thẻ ưu đãi trên nền kem. Khi có nhiều thẻ, hai nút mũi tên 48 dp cạnh tiêu đề chuyển vòng qua các ưu đãi và hiển thị vị trí ở giữa. Trình đọc màn hình thông báo vị trí và tên ưu đãi. Cụm nút xuống dòng khi màn hình hẹp hoặc chữ được phóng to.

Banner giữ ưu đãi đang xem sau khi làm mới nếu voucher vẫn còn hạn. App tự ẩn voucher khi đến hạn và ẩn cả khu vực khi danh sách trống.

## Theo dõi đơn giao hàng

Trong chi tiết đơn ONLINE đã hoàn thành, thẻ đánh giá giao hàng nằm ngay dưới thông tin giao hàng. Khách thấy số sao, nhận xét, ảnh đã gửi và có thể sửa. Biểu mẫu dạng sheet cho chọn 1–5 sao, nhận xét tối đa 500 ký tự và tối đa 5 ảnh JPG/PNG/WEBP, mỗi ảnh không quá 4 MB. Nút gửi hiển thị trạng thái đang lưu và lỗi cạnh biểu mẫu; sau khi lưu, chi tiết đơn được tải lại.

Từ chi tiết đơn, nút **Theo dõi tài xế** mở bản đồ. Điểm GPS của tài xế dùng biểu tượng người lái xe trên nền đỏ sẫm. Phần trạng thái ghi thời điểm cập nhật và cho biết khi đang chờ GPS hoặc đang hiển thị vị trí ghi nhận gần nhất. Nút **Về vị trí tài xế** đưa bản đồ về điểm GPS sau khi khách kéo bản đồ.

Bản đồ vẫn hiển thị tuyến từ quán đến điểm giao nếu có dữ liệu tuyến. Khi đơn đã giao hoặc bị hủy, màn hình dừng theo dõi và bỏ biểu tượng tài xế.

## Đánh giá món

Thẻ món có đánh giá hiển thị điểm trung bình và số lượt trên ảnh. Khách cũng có thể mở màn đánh giá từ nút **Xem đánh giá** trong chi tiết món. Màn này hiển thị nhận xét công khai, điểm sao, ảnh có thể mở lớn và điều khiển xem các trang đánh giá cũ hơn hoặc mới hơn.

## Shipper

Màn Thu nhập mở từ nút trên AppBar shipper, dùng bộ lọc Hôm nay/Tuần này/Tháng này, hai thẻ tổng quan và danh sách tiền công từng đơn. Hiển thị quãng đường thực, quãng đường tính công, đơn giá và tiền công từ API; không cộng COD thu hộ vào thu nhập.

Màn hình shipper dùng bốn thẻ thống kê theo lưới hai cột trên điện thoại, thanh tab cuộn ngang theo thứ tự đơn gần nhất → được phân công → đang giao → chờ xác nhận → hoàn tất. Giữ trạng thái vị trí và lỗi API rõ ràng; lỗi của một nguồn dữ liệu không xóa dữ liệu đã tải từ nguồn khác. Thẻ đơn giữ các bước giao, thông tin người nhận, thanh toán và hành động tương ứng với trạng thái.
# Completed order feedback

After an order is completed, place the meal and delivery review actions near the top of its detail screen. A combo opens its own review screen; its component items remain visible in the order but do not show duplicate review buttons. Delivery feedback appears only for online orders.
