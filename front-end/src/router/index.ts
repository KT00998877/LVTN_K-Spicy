import { createRouter, createWebHistory } from 'vue-router'

import { useAuthStore } from '@/stores/auth'
import { useStaffStore } from '@/stores/staff'
import type { StaffRole } from '@/types/staff'
import { applyThemeForRoute } from '@/composables/useTheme'

const HomeView = () => import('../views/HomeView.vue')
const AboutView = () => import('../views/AboutView.vue')
const ReservationView = () => import('../views/ReservationView.vue')
const MenuView = () => import('../views/MenuView.vue')
const FeaturedMenuView = () => import('../views/FeaturedMenuView.vue')
const FavoritesView = () => import('../views/FavoritesView.vue')
const CheckoutView = () => import('../views/CheckoutView.vue')
const LoginView = () => import('../views/auth/LoginView.vue')
const RegisterView = () => import('../views/auth/RegisterView.vue')
const ForgotPasswordView = () => import('../views/auth/ForgotPasswordView.vue')
const ResetPasswordView = () => import('../views/auth/ResetPasswordView.vue')
const AccountView = () => import('../views/auth/AccountView.vue')
const OrderDetailView = () => import('../views/OrderDetailView.vue')

// ===== Staff (lazy) =====
const StaffLayout          = () => import('../components/staff/StaffLayout.vue')
// Waiter
const WaiterTablesView     = () => import('../views/staff/waiter/WaiterTablesView.vue')
const WaiterOrdersView     = () => import('../views/staff/waiter/WaiterOrdersView.vue')
const WaiterOrderDetailView= () => import('../views/staff/waiter/WaiterOrderDetailView.vue')
// Kitchen
const KitchenQueueView     = () => import('../views/staff/kitchen/KitchenQueueView.vue')
const KitchenReadyView     = () => import('../views/staff/kitchen/KitchenReadyView.vue')
const KitchenHistoryView    = () => import('../views/staff/kitchen/KitchenHistoryView.vue')
const DailyStockSheetView  = () => import('../views/staff/DailyStockSheetView.vue')
// Cashier
const CashierInvoicesView  = () => import('../views/staff/cashier/CashierInvoicesView.vue')
const CashierReservationsView = () => import('../views/staff/cashier/CashierReservationsView.vue')
const StaffTableScheduleView = () => import('../views/staff/StaffTableScheduleView.vue')
const CashierRevenueView   = () => import('../views/staff/cashier/CashierRevenueView.vue')
// Manager
const ManagerDashboardView = () => import('../views/staff/manager/ManagerDashboardView.vue')
const ManagerMenuView      = () => import('../views/staff/manager/ManagerCatalogView.vue')
const ManagerFlashSaleView = () => import('../views/staff/manager/ManagerMenuView.vue')
const ManagerInventoryView = () => import('../views/staff/manager/ManagerStockView.vue')
const ManagerWarehouseSection = () => import('../views/staff/manager/ManagerWarehouseSection.vue')
// Phase 7 — Statistics dashboard (end-to-end với Phase 6 API).
const ManagerStatisticsView = () => import('../views/staff/manager/ManagerStatisticsView.vue')
const ManagerPromotionStatisticsView = () => import('../views/staff/manager/ManagerPromotionStatisticsView.vue')
// Phase 3 — Promotions & Vouchers management
const ManagerPromotionsView = () => import('../views/staff/manager/ManagerPromotionsView.vue')
// Phase 6.1 — AI Marketing Studio
const ManagerMarketingView = () => import('../views/staff/manager/ManagerMarketingView.vue')
// Phase 2 — Inventory & Recipe
const ManagerIngredientsView = () => import('../views/staff/manager/ManagerIngredientsView.vue')
const ManagerRecipeView      = () => import('../views/staff/manager/ManagerRecipeView.vue')
// Phase 4 — Stock flow
const ManagerStockImportsView       = () => import('../views/staff/manager/ManagerStockImportsView.vue')
const ManagerPurchaseOrdersView     = () => import('../views/staff/manager/ManagerPurchaseOrdersView.vue')
const ManagerStockTransactionsView  = () => import('../views/staff/manager/ManagerStockTransactionsView.vue')
// Phase F — Tiêu hao món bán + yêu cầu nhập kho từ bếp
// Phase 3 — Combo nước uống (gợi ý món do quản lý cấu hình)
const ManagerSuggestionsView        = () => import('../views/staff/manager/ManagerSuggestionsView.vue')
const ManagerDeliveryRatingView    = () => import('../views/staff/manager/ManagerDeliveryRatingView.vue')
const ManagerFoodReviewsView       = () => import('../views/staff/manager/ManagerFoodReviewsView.vue')
const SupplierPricesView           = () => import('../views/staff/SupplierPricesView.vue')

const router = createRouter({
    history: createWebHistory(import.meta.env.BASE_URL),
    routes: [
        { path: '/payment/vnpay/result', name: 'vnpay-result', component: () => import('../views/VNPayResultView.vue'), meta: { requiresAuth: true, title: 'Kết quả thanh toán VNPay' } },
        { path: '/payment/paypal/result', name: 'paypal-result', component: () => import('../views/VNPayResultView.vue'), meta: { requiresAuth: true, title: 'Kết quả thanh toán PayPal Sandbox' } },
        { path: '/lien-he', name: 'contact', component: () => import('../views/EmailContactView.vue'), meta: { title: 'Liên hệ' } },
        { path: '/lien-he/phan-hoi/:id(\\d+)', name: 'contact-reply', component: () => import('../views/ContactReplyView.vue'), meta: { title: 'Theo dõi liên hệ' } },
        { path: '/tin-vui', redirect: '/tin-vui/tin-moi' },
        { path: '/tin-moi', alias: '/tin-vui/tin-moi', name: 'customer-news', component: () => import('../views/CustomerContentView.vue'), meta: { title: 'Tin mới' } },
        { path: '/tin-vui/tin-khai-truong', redirect: { name: 'customer-news' } },
        { path: '/bai-viet/:slug', alias: '/blog/:slug', name: 'customer-article', component: () => import('../views/CustomerContentView.vue'), meta: { title: 'Bài viết' } },
        // Phase 5 — Campaigns public (gắn nhiều voucher + promotion vào 1 chiến dịch).
        { path: '/khuyen-mai', alias: '/tin-vui/tin-khuyen-mai', name: 'campaign-list', component: () => import('../views/CampaignListView.vue'), meta: { title: 'Khuyến mãi' } },
        { path: '/khuyen-mai/:slug', alias: '/tin-vui/tin-khuyen-mai/:slug', name: 'campaign-detail', component: () => import('../views/CampaignDetailView.vue'), meta: { title: 'Chi tiết ưu đãi' } },
        { path: '/ban-chay', name: 'best-sellers', component: () => import('../views/CustomerContentView.vue'), meta: { title: 'Món bán chạy' } },
        { path: '/khong-gian', name: 'customer-tables', component: () => import('../views/CustomerContentView.vue'), meta: { title: 'Không gian nhà hàng' } },
        { path: '/dat-ban', name: 'reservation', component: ReservationView, meta: { title: 'Đặt bàn - Mì Cay Hàn Quốc' } },
        {
            path: '/',
            name: 'home',
            component: HomeView,
            meta: { title: 'Mì Cay Hàn Quốc - Korean Spice House' },
        },
        {
            path: '/thuc-don',
            name: 'menu',
            component: MenuView,
            meta: { title: 'Thực đơn - Mì Cay Hàn Quốc' },
        },
        {
            path: '/thuc-don/:slug',
            name: 'menu-item-detail',
            component: () => import('../views/MenuItemDetailView.vue'),
            meta: { title: 'Chi tiết món - Mì Cay Hàn Quốc' },
        },
        {
            path: '/mon-dac-sac',
            name: 'featured-menu',
            component: FeaturedMenuView,
            meta: { title: 'Món đặc sắc - Mì Cay Hàn Quốc' },
        },
        {
            path: '/mon-yeu-thich',
            name: 'favorites',
            component: FavoritesView,
            meta: { title: 'Món yêu thích - Mì Cay Hàn Quốc', requiresAuth: true },
        },
        {
            path: '/gio-hang',
            name: 'cart',
            component: CheckoutView,
            meta: { title: 'Giỏ hàng - Mì Cay Hàn Quốc', requiresAuth: true },
        },
        {
            path: '/thanh-toan',
            name: 'checkout',
            component: CheckoutView,
            meta: { title: 'Thanh toán - Mì Cay Hàn Quốc', requiresAuth: true },
        },
        {
            path: '/thanh-toan/ma-giam-gia',
            name: 'checkout-vouchers',
            component: CheckoutView,
            meta: { title: 'Chọn mã giảm giá - Mì Cay Hàn Quốc', requiresAuth: true },
        },
        {
            path: '/about',
            name: 'about',
            component: AboutView,
            meta: { title: 'Giới thiệu - Mì Cay Hàn Quốc' },
        },
        // ===== Auth =====
        {
            path: '/dang-nhap',
            name: 'login',
            component: LoginView,
            meta: { title: 'Đăng nhập - Mì Cay Hàn Quốc', guestOnly: true },
        },
        {
            path: '/dang-nhap/google/callback',
            name: 'google-callback',
            component: () => import('../views/auth/GoogleCallbackView.vue'),
            meta: { title: 'Đăng nhập bằng Google - Mì Cay Hàn Quốc' },
        },
        {
            path: '/dang-ky',
            name: 'register',
            component: RegisterView,
            meta: { title: 'Đăng ký tài khoản - Mì Cay Hàn Quốc', guestOnly: true },
        },
        {
            path: '/quen-mat-khau',
            name: 'forgot-password',
            component: ForgotPasswordView,
            meta: { title: 'Quên mật khẩu - Mì Cay Hàn Quốc', guestOnly: true },
        },
        {
            path: '/dat-lai-mat-khau',
            name: 'reset-password',
            component: ResetPasswordView,
            meta: { title: 'Đặt lại mật khẩu - Mì Cay Hàn Quốc', guestOnly: true },
        },
        {
            path: '/tai-khoan',
            name: 'account',
            component: AccountView,
            meta: { title: 'Tài khoản của tôi', requiresAuth: true },
        },
        {
            path: '/tai-khoan/don-hang/:id',
            name: 'order-detail',
            component: OrderDetailView,
            meta: { title: 'Chi tiết đơn hàng', requiresAuth: true },
        },

        // ===== Staff =====
        {
            path: '/staff',
            redirect: '/staff/login',
        },
        {
            path: '/staff/login',
            name: 'staff-login',
            redirect: (to) => ({ name: 'login', query: to.query }),
            meta: { title: 'Đăng nhập nhân viên - Mì Cay Hàn Quốc', guestOnlyStaff: true },
        },
        {
            path: '/staff/waiter',
            component: StaffLayout,
            meta: { requiresStaffRole: ['WAITER'] as StaffRole[] },
            children: [
                { path: '', redirect: '/staff/waiter/tables' },
                { path: 'tables',        name: 'waiter-tables',        component: WaiterTablesView,     meta: { title: 'Sơ đồ bàn',         subtitle: 'Quản lý bàn và phiên phục vụ' } },
                { path: 'orders',        name: 'waiter-orders',        component: WaiterOrdersView,     meta: { title: 'Đơn đang phục vụ', subtitle: 'Theo dõi các đơn đang mở' } },
                { path: 'orders/:id',    name: 'waiter-order-detail',  component: WaiterOrderDetailView, meta: { title: 'Chi tiết đơn',     subtitle: 'Thêm món cho khách' } },
            ],
        },
        {
            path: '/staff/kitchen',
            component: StaffLayout,
            meta: { requiresStaffRole: ['KITCHEN'] as StaffRole[] },
            children: [
                { path: '', redirect: '/staff/kitchen/queue' },
                { path: 'queue',     name: 'kitchen-queue',     component: KitchenQueueView,     meta: { title: 'Món cần chế biến', subtitle: 'Danh sách món cần làm' } },
                { path: 'preparing', name: 'kitchen-preparing', redirect: to => ({ name: 'kitchen-queue', query: to.query }) },
                { path: 'ready',     name: 'kitchen-ready',     component: KitchenReadyView,     meta: { title: 'Món đã sẵn sàng',  subtitle: 'Theo dõi món đã hoàn thành' } },
                { path: 'history', name: 'kitchen-history', component: KitchenHistoryView, meta: { title: 'Lịch sử chế biến', subtitle: 'Theo dõi món đã chế biến và nguyên liệu sử dụng' } },
                { path: 'availability', name: 'kitchen-availability', redirect: to => ({ name: 'kitchen-history', query: to.query }) },
                { path: 'daily-stock', name: 'kitchen-daily-stock', component: DailyStockSheetView, meta: { title: 'Sổ kho hằng ngày', subtitle: 'Đếm và chốt tồn cuối ngày' } },
            ],
        },
        {
            path: '/staff/cashier',
            component: StaffLayout,
            meta: { requiresStaffRole: ['CASHIER'] as StaffRole[] },
            children: [
                { path: '', redirect: '/staff/cashier/invoices' },
                { path: 'tables', name: 'cashier-table-schedule', component: StaffTableScheduleView, meta: { title: 'Lịch bàn' } },
                { path: 'invoices',     name: 'cashier-invoices',     component: CashierInvoicesView,     meta: { title: 'Quản lý hóa đơn',  subtitle: 'Hóa đơn cần thanh toán và đã thanh toán' } },
                { path: 'reconciliation', name: 'cashier-reconciliation', component: () => import('../views/staff/cashier/CashierReconciliationView.vue'), meta: { title: 'Đối soát giao dịch', subtitle: 'Thống kê tiền mặt và chuyển khoản theo khoảng thời gian' } },
                { path: 'online-orders',name: 'cashier-online-orders',component: () => import('../views/staff/manager/ManagerOnlineOrdersView.vue'), meta: { title: 'Đơn giao hàng', subtitle: 'Xác nhận, từ chối, bàn giao shipper' } },
                { path: 'reservations', name: 'cashier-reservations', component: CashierReservationsView, meta: { title: 'Đặt bàn trước',    subtitle: 'Xác nhận đặt bàn' } },
                { path: 'revenue',      name: 'cashier-revenue',      component: CashierRevenueView,      meta: { title: 'Đối soát cuối ngày', subtitle: 'Kiểm đếm két và chốt bàn giao' } },
            ],
        },
        {
            path: '/staff/shipper',
            component: StaffLayout,
            meta: { requiresStaffRole: ['SHIPPER'] as StaffRole[] },
            children: [
                { path: '', name: 'shipper-home', component: () => import('../views/staff/shipper/ShipperHomeView.vue'), meta: { title: 'Giao hàng', subtitle: 'Đơn đang giao và lịch sử' } },
                { path: 'earnings', name: 'shipper-earnings', component: () => import('../views/staff/shipper/ShipperEarningsView.vue'), meta: { title: 'Thu nhập', subtitle: 'Tiền công giao hàng theo từng đơn' } },
            ],
        },
        {
            path: '/staff/manager',
            component: StaffLayout,
            meta: { requiresStaffRole: ['MANAGER'] as StaffRole[] },
            children: [
                { path: '', redirect: '/staff/manager/dashboard' },
                { path: 'tables', name: 'manager-table-schedule', component: StaffTableScheduleView, meta: { title: 'Lịch bàn' } },
                { path: 'reservations', name: 'manager-reservations', component: CashierReservationsView, meta: { title: 'Đặt bàn trước', subtitle: 'Xác nhận đặt bàn' } },
                { path: 'accounts', name: 'manager-accounts', component: () => import('../views/staff/manager/ManagerAccountsView.vue'), meta: { title: 'Quản lý tài khoản' } },
                { path: 'permissions', name: 'manager-permissions', component: () => import('../views/staff/manager/ManagerAccountsView.vue'), meta: { title: 'Phân quyền' } },
                { path: 'security', redirect: '/staff/manager/dashboard' },
                { path: 'orders', name: 'manager-orders', component: () => import('../views/staff/manager/ManagerSalesView.vue'), meta: { title: 'Đơn hàng & hóa đơn' } },
                { path: 'invoices', name: 'manager-invoices', redirect: to => ({ name: 'manager-orders', query: to.query, hash: to.hash }) },
                { path: 'online-orders', name: 'manager-online-orders', component: () => import('../views/staff/manager/ManagerOnlineOrdersView.vue'), meta: { title: 'Đơn giao hàng', subtitle: 'Xác nhận, từ chối, bàn giao shipper' } },
                { path: 'live-chat', name: 'manager-live-chat', component: () => import('../views/staff/manager/ManagerLiveChatView.vue'), meta: { title: 'Tư vấn trực tiếp', subtitle: 'Trả lời khách đang chờ' } },
                { path: 'contacts', name: 'manager-contacts', component: () => import('../views/staff/manager/ManagerContactsView.vue'), meta: { title: 'Liên hệ khách hàng', subtitle: 'Đọc lời nhắn và phản hồi khách hàng' } },
                {
                    path: 'inventory',
                    component: ManagerWarehouseSection,
                    props: { section: 'stock' },
                    children: [
                        { path: '', name: 'manager-inventory', component: ManagerInventoryView, meta: { title: 'Kho hàng', subtitle: 'Xem tồn kho và ghi nhận xuất kho' } },
                        { path: 'lots', name: 'manager-stock-lots', component: () => import('../views/staff/manager/ManagerStockLotsView.vue'), meta: { title: 'Lô hàng', subtitle: 'Theo dõi hạn sử dụng và tồn theo lô' } },
                        { path: '/staff/manager/ingredients', name: 'manager-ingredients', component: ManagerInventoryView, meta: { title: 'Nguyên liệu', subtitle: 'Danh sách nguyên liệu và đơn vị tính' } },
                        { path: '/staff/manager/ingredients/manager', name: 'manager-ingredients-crud', component: ManagerIngredientsView, meta: { title: 'Quản lý nguyên liệu' } },
                    ],
                },
                { path: 'recipes', name: 'manager-recipes', component: ManagerRecipeView, meta: { title: 'Công thức món ăn', subtitle: 'Định lượng nguyên liệu theo món' } },
                {
                    path: 'purchase-orders',
                    component: ManagerWarehouseSection,
                    props: { section: 'receiving' },
                    children: [
                        { path: '', name: 'manager-purchase-orders', component: ManagerPurchaseOrdersView, meta: { title: 'Yêu cầu nhập hàng', subtitle: 'Gửi yêu cầu và kiểm nhận hàng tại kho' } },
                        { path: '/staff/manager/stock-imports', name: 'manager-stock-imports', component: ManagerStockImportsView, meta: { title: 'Phiếu nhập kho', subtitle: 'Theo dõi phiếu nháp và phiếu đã xác nhận' } },
                        { path: '/staff/manager/supplier-prices', name: 'manager-supplier-prices', component: SupplierPricesView, meta: { title: 'Giá nhập', subtitle: 'Cập nhật quy cách mua và giá nhập' } },
                    ],
                },
                { path: 'stock-transactions', name: 'manager-stock-transactions', component: ManagerStockTransactionsView, meta: { title: 'Lịch sử giao dịch kho', subtitle: 'IMPORT · EXPORT · WASTE · ADJUSTMENT' } },
                { path: 'stocktake', redirect: '/staff/manager/inventory' },
                { path: 'consumption', redirect: '/staff/manager/inventory' },
                { path: 'daily-stock', name: 'manager-daily-stock', component: DailyStockSheetView, meta: { title: 'Sổ kho hằng ngày', subtitle: 'Xem số bếp đã chốt' } },
                { path: 'categories', name: 'manager-categories', component: ManagerMenuView, meta: { title: 'Danh mục món ăn', subtitle: 'Phân nhóm và sắp xếp thực đơn' } },
                { path: 'dashboard', name: 'manager-dashboard', component: ManagerDashboardView, meta: { title: 'Dashboard',           subtitle: 'Tổng quan hoạt động nhà hàng' } },
                { path: 'menu',      name: 'manager-menu',      component: ManagerMenuView,      meta: { title: 'Quản lý thực đơn',   subtitle: 'Món ăn, danh mục, topping' } },
                { path: 'combos',    name: 'manager-combos',    component: ManagerSuggestionsView, meta: { title: 'Quản lí combo món ăn', subtitle: 'Gợi ý món đi kèm và giá combo' } },
                { path: 'delivery-ratings', name: 'manager-delivery-ratings', component: ManagerDeliveryRatingView, meta: { title: 'Đánh giá giao hàng', subtitle: 'Chấm điểm dịch vụ giao và phân tích theo shipper' } },
                { path: 'food-reviews', name: 'manager-food-reviews', component: ManagerFoodReviewsView, meta: { title: 'Đánh giá món', subtitle: 'Phản hồi và quản lý đánh giá của khách' } },
                { path: 'staff', name: 'manager-staff', redirect: (to) => ({ name: 'manager-accounts', query: { ...to.query, staff: '1' }, hash: to.hash }) },
                { path: 'statistics', name: 'manager-statistics', component: ManagerStatisticsView, meta: { title: 'Thống kê tổng quan', subtitle: 'Thống kê và phân tích dữ liệu hoạt động' } },
                { path: 'promotion-statistics', name: 'manager-promotion-statistics', component: ManagerPromotionStatisticsView, meta: { title: 'Thống kê khuyến mãi', subtitle: 'Hiệu quả chương trình khuyến mãi và voucher' } },
                { path: 'promotions', name: 'manager-promotions', component: ManagerPromotionsView, meta: { title: 'Khuyến mãi', subtitle: 'Tạo, gửi mã và đăng chương trình ưu đãi' } },
                { path: 'flash-sales', name: 'manager-flash-sales', component: ManagerFlashSaleView, meta: { title: 'Flash Sale', subtitle: 'Đặt lịch giảm giá theo món' } },
                { path: 'marketing-campaigns', name: 'manager-marketing-campaigns', redirect: (to) => ({ name: 'manager-promotions', query: { ...to.query, tab: undefined }, hash: to.hash }) },
                { path: 'marketing', name: 'manager-marketing', component: ManagerMarketingView, meta: { title: 'Quản lý bài viết', subtitle: 'Soạn, duyệt và xuất bản bài viết' } },
                { path: 'report', name: 'manager-report', redirect: to => ({
                    name: 'manager-statistics',
                    query: { ...to.query, ...(to.query.from && to.query.to ? { period: 'custom' } : {}) },
                    hash: '#report-export',
                }) },
            ],
        },
    ],
    scrollBehavior(to, from, savedPosition) {
        if (savedPosition) return savedPosition
        if (to.name === 'menu' && from.name === 'menu' && to.path === from.path && to.hash === from.hash) return false
        if (to.hash && to.name !== 'contact-reply') return { el: to.hash, behavior: 'smooth' }
        return { top: 0 }
    },
})

/**
 * Auth guards
 *  - requiresAuth:        bắt buộc đăng nhập customer
 *  - guestOnly:           chỉ cho khách (đã login → redirect về trang chủ)
 *  - requiresStaffRole:   chỉ cho staff có role phù hợp
 *  - guestOnlyStaff:      chỉ cho staff chưa đăng nhập
 *
 * Quy tắc tách biệt 2 hệ thống đăng nhập:
 *  - Customer auth  → dùng /dang-nhap, /tai-khoan
 *  - Staff auth     → dùng /staff/login, /staff/{role}/*
 *  - Customer đã đăng nhập KHÔNG được vào /staff/login (và ngược lại).
 *
 * Lưu ý: dùng callback form `next` cho tương thích, nhưng đã await init()
 * để state được hydrate xong trước khi check guard (tránh race condition).
 */
const staffRoots: Record<StaffRole, string> = { WAITER: '/staff/waiter/tables', KITCHEN: '/staff/kitchen/queue', CASHIER: '/staff/cashier/invoices', SHIPPER: '/staff/shipper', MANAGER: '/staff/manager/dashboard' }

router.beforeEach(async (to, _from) => {
    const authStore = useAuthStore()
    const staffStore = useStaffStore()

    // Đợi hydrate xong từ localStorage (nếu chưa hydrate) trước khi check guard.
    await authStore.init()
    await staffStore.init()

    // Nhân viên chỉ sử dụng giao diện của vai trò được API xác nhận.
    if (staffStore.isLoggedIn && staffStore.currentRole && !to.meta.requiresStaffRole) {
        return staffRoots[staffStore.currentRole]
    }

    // ============== Customer auth ==============
    if (to.meta.requiresAuth && !authStore.isAuthenticated) {
        return { name: 'login', query: { redirect: to.fullPath } }
    }

    if (to.meta.guestOnly && authStore.isAuthenticated) {
        return { name: 'home' }
    }

    // ============== Tách biệt 2 hệ thống đăng nhập ==============
    // Customer đã đăng nhập → chặn không cho vào trang staff (kể cả /staff/login)
    if (to.path.startsWith('/staff') && authStore.isAuthenticated) {
        return { name: 'home' }
    }

    // Nhân viên đã đăng nhập → chặn không cho vào trang auth customer
    if (
        staffStore.isLoggedIn
        && (to.name === 'login' || to.name === 'register')
        && !to.path.startsWith('/staff')
    ) {
        return staffStore.currentRole ? staffRoots[staffStore.currentRole] : '/'
    }

    // ============== Staff auth + role guard ==============
    if (to.meta.requiresStaffRole) {
        const roles = to.meta.requiresStaffRole as StaffRole[]
        if (!staffStore.isLoggedIn || !staffStore.currentRole) {
            return { name: 'login', query: { redirect: to.fullPath } }
        }
        if (!roles.includes(staffStore.currentRole)) {
            // Không đúng role → về trang mặc định của role hiện tại
            const root: Record<StaffRole, string> = {
                WAITER:  '/staff/waiter/tables',
                KITCHEN: '/staff/kitchen/queue',
                CASHIER: '/staff/cashier/invoices',
                SHIPPER: '/staff/shipper', MANAGER: '/staff/manager/dashboard',
            }
            return root[staffStore.currentRole] ?? '/staff/login'
        }
    }

    if (to.meta.guestOnlyStaff && staffStore.isLoggedIn && staffStore.currentRole) {
        const root: Record<StaffRole, string> = {
            WAITER:  '/staff/waiter/tables',
            KITCHEN: '/staff/kitchen/queue',
            CASHIER: '/staff/cashier/invoices',
            SHIPPER: '/staff/shipper', MANAGER: '/staff/manager/dashboard',
        }
        return root[staffStore.currentRole]
    }
})

router.afterEach((to) => {
    const title = (to.meta?.title as string) || 'Mì Cay Hàn Quốc'
    if (typeof document !== 'undefined') {
        document.title = title
    }
})

export default router

/**
 * Scope <body> cho foundation form CSS.
 *
 * Khi route là staff → xoá class 'customer-scope' trên <body>, nghĩa là các
 * selector trong `assets/foundation.css` (form-control, form-label, ...) sẽ
 * KHÔNG áp dụng cho các raw <input>/<select>/<textarea> ở staff views.
 *
 * Ngược lại: route customer (homepage, menu, checkout, reservation, login,
 * register, account, ...) → gắn class 'customer-scope' để form primitives
 * hoạt động.
 *
 * Việc này đảm bảo Phase 1 redesign form không vô tình đổi radius/padding/
 * focus glow của Staff/Admin UI.
 */
const STAFF_PREFIX = '/staff'

router.afterEach((to) => {
    if (typeof document === 'undefined') return
    const isStaffRoute = to.path.startsWith(STAFF_PREFIX)
    document.body.classList.toggle('customer-scope', !isStaffRoute)
    applyThemeForRoute()
})
