# Giao diện khách hàng mobile

Ứng dụng Flutter dùng các token trong `lib/app/theme.dart`: nền kem, điểm nhấn đỏ cay, chữ than và font Be Vietnam Pro. Trang chủ khách hàng giữ nhịp nội dung của web; các tác vụ mua hàng và đặt bàn dùng màn hình hoặc sheet riêng.

Chatbot là tác vụ của khách hàng, mở từ nút “Trợ lý” trong shell khách hàng. Màn chat dùng AppBar, vùng hội thoại cuộn, câu hỏi gợi ý, ô nhập có nhãn, trạng thái tải/lỗi và thẻ xác nhận thao tác. Nút xác nhận và hủy đều hiển thị; thao tác ghi chỉ chạy sau khi khách bấm xác nhận. Dùng màu và khoảng cách từ `AppColors` và `AppSpacing`; giữ vùng nhập trong `SafeArea` để bàn phím không che điều khiển.

Các màn hình hoặc thành phần khách hàng thêm sau này nên dùng lại token, nhãn tiếng Việt rõ nghĩa và kích thước chạm tối thiểu 48 dp.

## Đặt bàn

Phiếu sau khi gửi yêu cầu đặt bàn nằm trong vùng an toàn của màn hình. Khi thiếu chiều cao, khách có thể cuộn phiếu để đọc thông tin và đến hai nút điều hướng. Nhãn và giá trị tự xuống dòng trên màn hình hẹp hoặc khi tăng cỡ chữ.

## Thông báo khách hàng

Chuông 48 dp ở đầu trang chủ hiển thị số thông báo chưa đọc và mở màn danh sách. Khi khách đang ở trang chủ, thông báo mới có thể hiện thêm một lời nhắc ngắn với nút Xem. Thẻ thông báo ghi rõ trạng thái chưa đọc, tên ưu đãi hoặc cập nhật đặt bàn và hành động tương ứng. Flash Sale và combo mở thực đơn đã lọc. Ưu đãi có mã cho phép sao chép mã trước khi mở giỏ hàng. Phản hồi đặt bàn mở lịch sử đặt bàn trong app.

## Flash Sale

Trang chủ và Thực đơn chưa lọc dùng chung thẻ nền `AppColors.brandDark` với giá giảm màu vàng, giá gốc gạch ngang và thanh thời gian còn lại. Mỗi thẻ có nút Xem món tối thiểu 48 dp. Khu vực cuộn cùng nội dung và tự ẩn khi không còn ưu đãi đang diễn ra.

## Đánh giá món

Thẻ món có đánh giá hiển thị điểm trung bình và số lượt trên ảnh. Khách cũng có thể mở màn đánh giá từ nút **Xem đánh giá** trong chi tiết món. Màn này hiển thị nhận xét công khai, điểm sao, ảnh có thể mở lớn và điều khiển xem các trang đánh giá cũ hơn hoặc mới hơn.

## Shipper

Màn Thu nhập mở từ nút trên AppBar shipper, dùng bộ lọc Hôm nay/Tuần này/Tháng này, hai thẻ tổng quan và danh sách tiền công từng đơn. Hiển thị quãng đường thực, quãng đường tính công, đơn giá và tiền công từ API; không cộng COD thu hộ vào thu nhập.

Màn hình shipper dùng bốn thẻ thống kê theo lưới hai cột trên điện thoại, thanh tab cuộn ngang theo thứ tự đơn gần nhất → được phân công → đang giao → chờ xác nhận → hoàn tất. Giữ trạng thái vị trí và lỗi API rõ ràng; lỗi của một nguồn dữ liệu không xóa dữ liệu đã tải từ nguồn khác. Thẻ đơn giữ các bước giao, thông tin người nhận, thanh toán và hành động tương ứng với trạng thái.
