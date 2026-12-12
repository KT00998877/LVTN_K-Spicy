# Kspicy staff reports

## 1. Project overview

Surface profile: Dashboard / Admin / Data, improving the existing Vue 3 staff application for kitchen and delivery staff. This guide covers `/staff/kitchen/history` and `/staff/shipper/earnings`. Customer promotion guidance remains in [front-end/DESIGN_SYSTEM.md](front-end/DESIGN_SYSTEM.md).

## 2. Brand direction

Concept: a Kspicy preparation ledger that pairs the kitchen's dish timeline with ingredient consumption, using its existing burgundy navigation, warm surfaces and red actions. Use practical Vietnamese labels and explicit quantities. The supplied kitchen screenshot is the visual reference; preserve its shell, logo and typography.

Review finding: parallel tables became too narrow on laptop screens. Stack them at viewport widths of 1500px and below; retain parallel tables on wider kitchen displays. The resulting interface is a functional extension of the existing kitchen, with no new visual theme.

Shipper earnings concept: a delivery-pay ledger anchored by a burgundy total, a separate completed-order count and a clear breakdown of distance, rate and pay. The supplied shipper screenshot informed the redesign. Preserve the existing staff shell and replace the crowded, visually unstructured content. Review finding: the mobile period label wrapped and pagination buttons stacked unnecessarily; reduce their horizontal padding to preserve readable single-line controls at 375px.

## 3. Color system

Consume existing semantic tokens from `front-end/src/assets/main.css` and `dark.css`.

| Role | Light | Dark |
| --- | --- | --- |
| Background, dominant | `#FFF7F5` | `#171214` |
| Surface, secondary | `#FFFFFF` | `#282024` |
| Supporting surface | `#FBE9E5` | `#241B1E` |
| Brand ink / selection | `#861923` | `#F5D6D2` |
| Primary action, accent | `#D71920` | `#B5332D` |
| Primary action hover | `#B5111B` | `#952720` |
| Body text | `#241516` | `#F5EDEB` |
| Muted text | `#705957` | `#CAB8B5` |
| Dividers | `#EACCC5` | `#5A444A` |

Use `--status-success-*`, `--status-warning-*` and `--status-error-*` only with visible status labels. White is an existing intentional surface and action-text token. Group sections through surface color and spacing; use rules for table rows and input outlines.

The earnings total deliberately uses the existing brand-dark `#5E0F18` field, white value and brand-muted-inverse `#FFD8CE` supporting text in both themes. It is a summary emphasis, not a second page theme.

## 4. Typography system

Reuse Be Vietnam Pro for display headings and Inter / the existing UI font stack for controls and data. Vietnamese dish names remain readable within the established staff identity. Page heading: 28px, 24px below 700px; section heading: 20px; body, controls and captions: 16px; summary values: 36px, 28px below 700px. Body line height is 1.6. Numerical columns, times and totals use tabular numerals.

Earnings uses the same heading/body scale with 40px summary values, reducing to 32px below 700px. Its named scale is scoped through `--earnings-*-size` tokens. Format VND and two-decimal distances using Vietnamese number formatting. Separate delivery dates and times into two lines.

## 5. Layout system

Maximum content width: 1600px. Reuse the staff shell's 24px desktop and 16px mobile padding. Internal spacing follows 8, 12, 16, 20, 24 and 32px. Sequence: introduction, period filters, applied period, summary, preparation details, ingredient usage. The summary has three columns; below 700px it becomes three rows. Data columns have a 1.8:1 ratio and 24px gap above 1500px. Below that, stack them. Below 700px, dish rows become labeled two-column records. This operational surface has no hero, animation section or horizontal rail.

Earnings has a 1360px content width and 24px gaps. Sequence: title/refresh, preset period and date range, two-part summary, order ledger and clarification about money collected for the restaurant. The summary uses a 1.5:1 grid, stacked below 700px. Below 1100px the six-column ledger becomes labeled two-column records, with the order identity and pay spanning the full row. There is no horizontal table scrollbar.

## 6. Component system

Use native Vue templates, buttons, date inputs, tables and definition lists. No additional UI package or chart is needed. Buttons and inputs have a minimum 44px height and 8px corners. Presets form a labeled group with `aria-pressed`. The primary action is “Xem lịch sử”; refresh is “Làm mới”; failed requests offer “Thử lại”. History pagination uses “Trước” and “Sau”, 20 records per page. Ingredient statistics always cover the whole selected period.

Earnings keeps the existing “Hôm nay”, “Tuần này”, “Tháng này” filters, with the current month selected initially. Use 44px controls with 10px corners, a labeled `aria-pressed` group and a visible date range. Refresh is “Làm mới”; pagination is “Trang trước” / “Trang sau”. Empty results include a “Xem đơn giao” link to the shipper's delivery list. Pagination never changes the period-wide totals.

## 7. Card and section style

Filter and table surfaces use 16px corners with no shadow or decorative border. The summary uses open spacing and a single bottom divider. The unit-total inset uses the supporting surface and 8px corners. No gradients or glass effects.

Earnings summary and history use 20px corners. The summary is one surface divided into two metric regions, without nested cards, decorative borders or shadows. Period controls use a supporting surface and 12px group corners.

## 8. Icon system

Reuse the existing staff shell icons and native date-input calendar affordance. New controls use text; do not introduce an icon family or emoji decoration.

## 9. Image and asset rules

Reuse the existing `/logo/logo.png` through the staff shell. History rows present dish names, toppings and quantities as text. No generated images, stock photography or new media assets are required.

## 10. Animation and interaction system

Use existing CSS and native controls. Hover changes surface or action color; pressing buttons translates them by 1px. Keyboard focus uses a 3px brand-ink outline with 3px offset. Disabled controls reduce opacity and prevent repeated requests. No continuous animation or motion library. Loading has a status message and static placeholder rows; empty history and empty consumption have distinct guidance; errors are announced with `role="alert"` and offer retry. Default period is today in Vietnam. Presets apply immediately; custom dates apply on submit. Applied dates remain visible above results.

Earnings hides summary and history while loading or after a failed request, so an unavailable balance is not presented as zero. Loading uses static metric/table placeholders and a status message. Errors offer retry. Empty results explain when pay appears. Changing the period resets pagination to page one; reselecting the current period does not request data again. Keep all feature selectors scoped with the `earnings-` prefix.

## 11. Data and accessibility

Filter by cooking start in `Asia/Ho_Chi_Minh`, falling back to completion for dishes confirmed ready directly. Include kitchen dishes from closed orders. Ingredient usage comes from actual item exports minus item restores, including toppings, instead of current recipes. Keep totals separate by unit. Old dishes without exports have no inferred consumption. Inputs have associated labels; tables have captions and column headers; mobile records retain field labels. Status meaning is expressed in text. Requests are read-only and require KITCHEN or MANAGER access.

Earnings consumes the existing authenticated `/staff/deliveries/earnings` API and its stored amounts, rates, actual distance and billable distance. Missing actual distance reads “Chưa ghi nhận”. Do not recalculate pay in the browser or include money collected for the restaurant in income. Retain the existing period/date behavior. Tables have captions and column headers, and mobile records expose their field labels. No calculation or API contract changed in this redesign.

## 12. Verification and review

Vue type checking passed. Six history API tests passed with 39 assertions; 19 existing consumption and non-kitchen tests passed with 76 assertions. Browser checks used intercepted fixture responses, without changing live orders: presets, custom dates, pagination, error/retry, empty results and redirect from the former availability route passed, with no JavaScript errors. Screenshots at 375, 768, 1280, 1440 and 1920px had no horizontal document overflow. Wide, mobile and dark layouts were inspected.

Computed text contrast: selected preset 9.65:1 light / 11.67:1 dark; completed status 6.49:1 / 8.82:1; preparing status 6.37:1 / 8.83:1; canceled status 6.80:1 / 8.32:1; muted panel notes 6.45:1 / 8.35:1. Retain native date controls, the existing logo and theme even where a general design guideline suggests introducing alternatives. History uses pagination rather than virtualization. Performance targets remain LCP <2.5s, CLS <0.1 and INP <200ms; these were not measured. Route splitting, no new dependencies or media, bounded history pages and server aggregation support those targets.

Earnings verification: Vue type checking passed on the final workspace. Three existing backend earnings tests passed with 18 assertions. Browser checks with intercepted fixtures confirmed scoped CSS loading, empty/populated layouts, all three presets, pagination with unchanged totals, error/retry and no JavaScript errors. Screenshots at 375, 768, 1280 and 1920px had no horizontal document overflow; mobile and dark layouts were inspected. Computed contrast: total value 13.48:1, supporting text on burgundy 10.25:1, count labels 6.45:1 light / 8.35:1 dark, muted page text 6.10:1 / 9.74:1 and selected presets 9.65:1 / 11.67:1.

## 13. Future page instructions

Reuse the existing semantic palette, staff shell, type families, labeled date controls and table states. Keep preparation dates and ingredient units explicit. Do not add totals that combine incompatible units.

## 14. Update policy

Update this guide whenever kitchen history or shipper earnings layout, tokens, interactions or data semantics change. Keep customer-specific documentation in its existing frontend guide.
