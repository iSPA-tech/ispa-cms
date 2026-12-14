<?php

/**
 * What-changed notes of hub widget versions, shown in the admin widget update dialog ("Có gì mới").
 *
 * Hand-written, never generated. Format:
 *
 *   'widget_key' => [
 *       version (int, CalVer YYYYMMNN, shown as YYYY.MM.NN) => [
 *           ['type' => 'added' | 'changed' | 'fixed', 'vi' => 'Vietnamese text', 'en' => 'English text'],
 *           ...
 *       ],
 *   ],
 *
 * Rules (checked by Cms\Core\Support\Widget\WidgetChangeNotes on every load; a broken entry fails the build):
 * - at least one item per version, at most 50;
 * - both `vi` and `en` present and non-empty, at most 300 characters each, written for site operators (plain words,
 *   no internal codes);
 * - no other keys.
 *
 * Add the entry before running `cms:widget-bundle-build`; the build writes it next to the bundle as
 * `<bundle>.notes.json` (unsigned) and `cms:platform-widget-publish` stores it on the hub. Notes never go inside the
 * signed bundle. For a version already on the hub: `cms:widget-bundle-build <key> --hub-version=<v> --notes-only`,
 * then on the hub `cms:platform-widget-notes <key> <v> <file>`.
 */
return [
    'core.widget-1' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Thêm kiểu hiển thị dùng chung "Ảnh và nội dung" cho mọi website.', 'en' => 'Added the shared "Image and Text" design for every website.'],
        ],
        20261102 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its text color from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.widget-3' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Thêm kiểu hiển thị dùng chung "Trình chiếu banner" chạy trên mọi website.', 'en' => 'Added the shared "Banner Slider" design that runs on every website.'],
        ],
        20261102 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its text color from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.widget-4' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Thêm kiểu hiển thị dùng chung "Lưới sản phẩm" cho mọi website.', 'en' => 'Added the shared "Product Grid" design for every website.'],
        ],
        20261102 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its text color from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.widget-5' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Thêm kiểu hiển thị dùng chung "Địa điểm kèm địa chỉ và giờ mở cửa" cho mọi website.', 'en' => 'Added the shared "Location with Address and Hours" design for every website.'],
        ],
        20261102 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its text color from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.widget-6' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Thêm kiểu hiển thị dùng chung "Giới thiệu hai khối" cho mọi website.', 'en' => 'Added the shared "About, Two Rows" design for every website.'],
        ],
        20261102 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its text color from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.widget-2' => [
        20261101 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
    ],
    'core.widget-7' => [
        20261101 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
    ],
    'core.widget-8' => [
        20261101 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
    ],
    'core.widget-20' => [
        20261101 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
    ],
    'core.widget-21' => [
        20261101 => [
            ['type' => 'changed', 'vi' => 'Viết lại mô tả trong thư viện widget: khối hiển thị gì, bạn nhập gì và hợp với trang nào. Giao diện không đổi.', 'en' => 'The library description now says what the block shows, what you fill in and which page it suits. The design is unchanged.'],
        ],
    ],
    'core.testimonials' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: tối đa ba lời nhận xét của khách dạng thẻ, kèm tên, vai trò và ảnh. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: up to three customer quotes as cards, each with a name, a role and a photo. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.stats-band' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: dải nền tối với tối đa bốn con số lớn kèm chú thích. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a dark band with up to four large numbers and their labels. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.partners-strip' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: tiêu đề kèm hàng logo đối tác (tối đa mười hai ảnh) và danh sách tên dạng chữ. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a heading with a row of partner logos (up to twelve images) and a list of names as text. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.gallery-section' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: tiêu đề kèm lưới tối đa chín ảnh, ô trống được bỏ qua. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a heading with a grid of up to nine photos; empty slots are skipped. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.card-grid' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: tiêu đề, đoạn giới thiệu và lưới tối đa chín thẻ (tiêu đề, mô tả, ảnh). Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a heading, an introduction and a grid of up to nine cards (title, description, image). Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.checklist-band' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: tiêu đề, đoạn giới thiệu và danh sách mục có dấu tích xếp nhiều cột. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a heading, an introduction and a multi-column list of items with check marks. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.feature-split' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: một ảnh bên cạnh tiêu đề và danh sách các ý có dấu tích. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: one photo beside a heading and a list of points with check marks. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.value-cards-section' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: tiêu đề, đoạn giới thiệu và tối đa năm thẻ (ảnh, nhãn, tiêu đề, mô tả). Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a heading, an introduction and up to five cards (image, label, title, description). Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.cta-band' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: dải nền tối cuối trang với tiêu đề, mô tả và một nút bấm dẫn tới đường dẫn bạn nhập. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a dark closing band with a title, a description and one button that opens the link you enter. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
    'core.story-section' => [
        20261101 => [
            ['type' => 'added', 'vi' => 'Widget mới: khối chữ có tiêu đề, nội dung và liên kết bên cạnh bốn ảnh dọc. Có sẵn kiểu hiển thị dùng chung cho mọi website.', 'en' => 'New widget: a text block with a title, body and link beside four portrait photos. Comes with a shared design for every website.'],
        ],
        20261201 => [
            ['type' => 'changed', 'vi' => 'Kiểu hiển thị dùng chung lấy màu nhấn theo "Màu chính" và màu chữ theo "Màu chữ" trong Cài đặt, mục Giao diện trang, trên các giao diện có hỗ trợ. Khi chưa đặt màu, widget giữ nguyên như cũ.', 'en' => 'The shared design takes its accents from "Main color" and its text from "Text color" in Settings, Site look, on themes that support it. With no color set, the widget looks the same as before.'],
        ],
    ],
];
