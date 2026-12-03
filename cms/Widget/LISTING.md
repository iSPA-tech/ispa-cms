## vi
- display_name: Khu vực chung
- summary: Dành cho mọi website muốn tự thêm thông báo, nút bấm, ảnh quảng bá vào đầu trang, chân trang hoặc từng trang nội dung mà không cần nhờ lập trình viên.
- description:
  Mô-đun miễn phí, hợp với giáo xứ, trường học, cửa hàng, học viện và công ty. Giao diện website có sẵn các "khu vực chung": phía trên và dưới phần đầu trang, phía trên và dưới chân trang, trước và sau nội dung của một trang. Người quản trị đặt widget vào đó, ví dụ lịch lễ, thông báo tuyển sinh, khuyến mãi hay nút đăng ký.

  Mỗi widget có thể hiện trên mọi trang, trên mọi trang cùng loại, hoặc chỉ trên một trang. Người xem chỉ thấy thay đổi khi người quản trị bấm xuất bản, nên không bao giờ thấy nội dung đang sửa dở.

  Trong trang quản trị, người quản trị thêm widget vào khu vực, sửa chữ và ảnh ngay trên bản xem trước của website, sắp xếp lại, tắt tạm thời, xem danh sách thay đổi trước khi xuất bản, và quay lại bản cũ khi cần. Widget lấy từ Thư viện widget của website hoặc tải về từ kho iSPA.

  Mô-đun cần mô-đun Nội dung (Content) và giao diện website có đặt sẵn các khu vực. Máy chủ cần Redis (đã có trên máy chủ iSPA). Không có chi phí dịch vụ bên ngoài.
- features:
  - Đặt widget vào đầu trang, chân trang, hoặc trước và sau nội dung một trang.
  - Chọn hiện trên mọi trang, trên mọi trang cùng loại, hoặc chỉ một trang.
  - Sửa nội dung và xem trước toàn bộ website trước khi xuất bản.
  - Xem danh sách thay đổi, xuất bản một lần, và quay lại bản đã xuất bản trước đó.
  - Dùng widget tự tạo trên website hoặc tải widget có sẵn từ kho iSPA.
  - Chặn khẩn cấp một widget để nó biến khỏi mọi trang ngay lập tức.
- faq:
  - Q: Mô-đun này cần những gì?
    A: Cần mô-đun Lõi và mô-đun Nội dung, và giao diện website phải đặt sẵn các khu vực (giao diện mới của iSPA đều có). Máy chủ cần Redis. Không mất phí dịch vụ bên ngoài.
  - Q: Có thể tùy chỉnh những gì?
    A: Nội dung, hình ảnh và kiểu hiển thị của từng widget, trang nào hiện widget nào, thứ tự trong mỗi khu vực. Lập trình viên có thể thêm khu vực riêng cho giao diện (ví dụ dưới ảnh trượt trang chủ) và tạo widget riêng cho website.
  - Q: Sửa xong thì người xem thấy ngay không?
    A: Không. Thay đổi được lưu thành bản nháp; người xem chỉ thấy sau khi bấm Xuất bản. Có thể xem trước toàn bộ website trước đó.
  - Q: Lỡ xuất bản sai thì sao?
    A: Mở lịch sử, chọn bản trước và khôi phục. Website trở về như cũ, bản sai vẫn được giữ trong lịch sử.
  - Q: Widget tải từ kho có an toàn không?
    A: Widget từ kho iSPA được ký và kiểm tra trước khi cài. Chỉ người được cấp quyền mới tải và cập nhật được.

## en
- display_name: Shared Areas
- summary: For any website that wants to add notices, buttons or promo images to the header, footer or individual pages by itself, without calling a developer.
- description:
  A free module that suits parishes, schools, shops, institutes and companies. The site design comes with "shared areas": above and below the header, above and below the footer, and before and after a page's content. Admins place widgets there, such as Mass times, an enrolment notice, a sale or a sign-up button.

  Each widget can show on every page, on every page of one type, or on one page only. Visitors see changes only after the admin publishes, so they never see half-finished edits.

  In the admin, staff add widgets to an area, edit text and images right on a preview of the website, reorder them, switch them off for a while, review the list of changes before publishing, and go back to an older version when needed. Widgets come from the site's own Widget library or are downloaded from the iSPA hub.

  The module needs the Content module and a site design that includes the areas. The server needs Redis (already present on iSPA servers). There is no external service cost.
- features:
  - Place widgets in the header, the footer, or before and after a page's content.
  - Choose every page, every page of one type, or a single page.
  - Edit content and preview the whole website before publishing.
  - Review the changes, publish them at once, and go back to an earlier published version.
  - Use widgets made on your site or download ready-made ones from the iSPA hub.
  - Emergency-block a widget so it disappears from every page at once.
- faq:
  - Q: What does this module need?
    A: The Core and Content modules, and a site design that includes the areas (all new iSPA designs do). The server needs Redis. No external service fees.
  - Q: What can be customized?
    A: Each widget's text, images and design, which pages show which widget, and the order inside each area. A developer can add areas of the site's own (for example below the home-page slider) and build widgets just for the site.
  - Q: Do visitors see my edits right away?
    A: No. Edits are kept as a draft; visitors see them only after you press Publish. You can preview the whole website first.
  - Q: What if I publish a mistake?
    A: Open the history, pick the previous version and restore it. The site goes back, and the wrong version stays in the history.
  - Q: Are widgets from the hub safe?
    A: Widgets from the iSPA hub are signed and checked before they are installed. Only people with permission can download or update them.
