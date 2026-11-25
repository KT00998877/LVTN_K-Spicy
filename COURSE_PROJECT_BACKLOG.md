# Kế hoạch cải tiến đồ án K-Spicy

Ưu tiên ổn định các luồng trình diễn, sau đó bổ sung **tìm món bằng AI nhỏ**. Demo thanh toán dùng VNPay Sandbox. Bước hoàn tiền được mô phỏng trong hệ thống và cần ghi rõ trên giao diện.

## Việc nên sửa trước khi demo

- [ ] **Đồng bộ kiểm thử Laravel với nghiệp vụ hiện tại.** Mốc rà soát là 207/228 ca đạt. Xử lý trước các ca nhập hàng thiếu dữ liệu giá hoặc gọi tuyến cũ, và fixture thực đơn thiếu cột flash sale. Kiểm lại các ca giao hàng, tư vấn trực tiếp và seed công thức còn lỗi. Hoàn thành khi bộ test chạy xanh và demo được luồng nhập hàng từ tạo yêu cầu đến cập nhật tồn kho.
- [ ] **Sửa bộ test web.** Mốc rà soát là 61/63 ca đạt khi buộc thoát. Rà lại kỳ vọng khi đổi bộ lọc thực đơn, kiểm tra quyền hiển thị nút hoàn tiền và dọn các timer của test tư vấn trực tiếp. Hoàn thành khi `npm test` tự kết thúc và chạy xanh.
- [ ] **Cập nhật Gemini cho marketing.** Thay giá trị mặc định `gemini-2.0-flash` đã ngừng hỗ trợ bằng model dùng được với cấu hình demo. Hiển thị rõ khi nội dung được tạo từ mẫu dự phòng. Kiểm tra cả lượt sinh bài thành công và lượt dùng mẫu. [Cấu hình hiện tại](back-end/config/ai.php) · [Lịch hỗ trợ model của Google](https://ai.google.dev/gemini-api/docs/deprecations)

## Chức năng nên làm

- [ ] **Ưu tiên · Tìm món theo câu tiếng Việt.** Tái sử dụng `multilingual-e5-small` của chatbot để tìm món theo mô tả, chẳng hạn “mì bò ít cay dưới 70k”. Laravel lọc giá, cấp cay và trạng thái bán. So sánh kết quả đúng trong 5 vị trí đầu với tìm kiếm hiện tại trên 20 câu mẫu, gồm câu không dấu. [Mô hình hiện có](AI-SERVICE/core/vector_retriever.py) · [Tìm kiếm thực đơn](back-end/app/Services/MenuService.php)
- [ ] **Nếu còn thời gian · Gợi ý giờ đặt bàn gần nhất.** Khi hết chỗ, hiển thị các khung giờ còn bàn theo số khách và khu vực. Dùng thời gian phục vụ dự kiến để xét bàn có trống ở khung giờ khách chọn. Kiểm tra tình huống bàn đang phục vụ buổi trưa nhưng khách muốn đặt buổi tối. [Luồng đặt bàn](back-end/app/Services/ReservationService.php)
- [ ] **Nếu còn thời gian · Dự báo thiếu nguyên liệu.** Mở rộng chỉ số số ngày còn đủ hàng thành gợi ý lượng nhập dựa trên mức tiêu hao và thời gian giao hàng. Bắt đầu bằng trung vị theo ngày trong tuần. Chỉ thử mô hình hồi quy nhỏ khi có đủ dữ liệu thực tế để so sánh sai số. [Báo cáo tiêu hao](back-end/app/Services/ConsumptionReportService.php)
