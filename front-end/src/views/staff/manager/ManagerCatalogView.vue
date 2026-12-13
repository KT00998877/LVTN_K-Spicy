<template>
  <div class="catalog">
    <header class="manager-heading">
      <div>
        <span class="eyebrow">QUẢN LÝ THỰC ĐƠN</span>
        <h2>{{ categoriesMode ? "Danh mục món ăn" : "Món ăn" }}</h2>
        <p>
          {{
            categoriesMode
              ? "Phân nhóm thực đơn, thiết lập thứ tự và trạng thái danh mục."
              : "Quản lý thông tin món, giá bán, ảnh minh họa và trạng thái phục vụ."
          }}
        </p>
      </div>
      <button
        class="manager-button primary"
        :disabled="loading"
        @click="edit()"
      >
        {{ categoriesMode ? "Thêm danh mục" : "Thêm món ăn" }}
      </button>
    </header>
    <div class="summary">
      <span>{{ categoriesMode ? rows.length : catalogTotal }} {{ categoriesMode ? "danh mục" : "món ăn" }}</span
      ><span>{{ categoriesMode ? rows.filter((r) => r.is_active).length : catalogActive }} đang hiển thị</span
      ><RouterLink
        :to="
          categoriesMode ? '/staff/manager/menu' : '/staff/manager/categories'
        "
        >{{
          categoriesMode ? "Quản lý món ăn" : "Quản lý danh mục"
        }}</RouterLink
      >
    </div>
    <div class="filters">
      <input
        v-model="search"
        aria-label="Tìm kiếm"
        placeholder="Tìm theo tên…"
      /><select
        v-if="!categoriesMode"
        v-model="categoryFilter"
        aria-label="Danh mục"
      >
        <option value="">Tất cả danh mục</option>
        <option v-for="c in categories" :key="c.id" :value="c.id">
          {{ c.name }}
        </option></select
      ><select v-model="status" aria-label="Trạng thái">
        <option value="all">Tất cả trạng thái</option>
        <option value="active">Đang hiển thị</option>
        <option value="hidden">Đã ẩn</option>
        <option v-if="!categoriesMode" value="unavailable">
          Ngừng bán
        </option></select
      ><button class="manager-button" :disabled="loading" @click="load()">
        Làm mới
      </button>
    </div>
    <p v-if="error" class="manager-notice error" role="alert">{{ error }}</p>
    <p v-else-if="actionError" class="manager-notice error" role="alert">
      {{ actionError }}
    </p>
    <p v-if="loading" class="manager-notice" role="status">Đang tải dữ liệu…</p>
    <template v-else-if="!error"
      ><p class="result-count">{{ resultCount }} kết quả</p>
      <p v-if="!resultCount" class="manager-notice">
        Chưa có kết quả. Hãy thêm mới hoặc thay đổi bộ lọc.
      </p>
      <div v-else class="catalog-table">
        <table>
          <thead>
            <tr>
              <th>{{ categoriesMode ? "Danh mục" : "Món ăn" }}</th>
              <th>{{ categoriesMode ? "Số món" : "Danh mục" }}</th>
              <th>{{ categoriesMode ? "Thứ tự" : "Giá bán" }}</th>
              <th>Trạng thái</th>
              <template v-if="!categoriesMode"
                ><th>Đặc sắc</th>
                <th>Bán chạy</th></template
              >
              <th>Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in paged" :key="row.id">
              <td>
                <div class="item-name">
                  <img
                    v-if="!categoriesMode && row.image_url"
                    :src="row.image_url"
                    :alt="row.name"
                    loading="lazy"
                  />
                  <div>
                    <strong>{{ row.name }}</strong
                    ><small>{{ row.description || "Chưa có mô tả" }}</small>
                  </div>
                </div>
              </td>
              <td>
                {{ categoriesMode ? row.menu_items_count : row.category }}
              </td>
              <td>
                {{ categoriesMode ? row.sort_order : money(row.price || 0) }}
              </td>
              <td>
                <span
                  class="status"
                  :class="{
                    muted:
                      !row.is_active || (!categoriesMode && !row.is_available),
                  }"
                  >{{
                    !row.is_active
                      ? "Đã ẩn"
                      : !categoriesMode && !row.is_available
                        ? "Ngừng bán"
                        : "Đang hiển thị"
                  }}</span
                >
              </td>
              <template v-if="!categoriesMode"
                ><td>
                  <label class="curation-toggle"
                    ><input
                      type="checkbox"
                      :checked="row.is_featured"
                      :disabled="isCurationUpdating(row.id)"
                      :aria-label="`${row.is_featured ? 'Tắt' : 'Bật'} món đặc sắc cho ${row.name}`"
                      @change="toggleCuration(row, 'is_featured')"
                    /><span></span></label
                  >
                </td>
                <td>
                  <label class="curation-toggle"
                    ><input
                      type="checkbox"
                      :checked="row.is_best_seller"
                      :disabled="isCurationUpdating(row.id)"
                      :aria-label="`${row.is_best_seller ? 'Tắt' : 'Bật'} món bán chạy cho ${row.name}`"
                      @change="toggleCuration(row, 'is_best_seller')"
                    /><span></span></label
                  >
                </td></template
              >
              <td>
                <button class="manager-button" @click="edit(row)">
                  Chỉnh sửa
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="resultCount > pageSize" class="pagination">
        <button class="manager-button" :disabled="page === 1" @click="page--">
          Trước</button
        ><span
          >Trang {{ page }} / {{ Math.ceil(resultCount / pageSize) }}</span
        ><button
          class="manager-button"
          :disabled="page * pageSize >= resultCount"
          @click="page++"
        >
          Sau
        </button>
      </div>
    </template>
    <dialog ref="dialog" @cancel="cancelDialog" @click="backdrop">
      <form @submit.prevent="save">
        <header>
          <h3>
            {{ editingId ? "Chỉnh sửa" : "Thêm mới" }}
            {{ categoriesMode ? "danh mục" : "món ăn" }}
          </h3>
          <button type="button" :disabled="saving" @click="close">Đóng</button>
        </header>
        <div class="form-body">
          <p v-if="formError" class="manager-notice error" role="alert">
            {{ formError }}
          </p>
          <label
            >Tên {{ categoriesMode ? "danh mục" : "món ăn"
            }}<input
              v-model="form.name"
              required
              :maxlength="categoriesMode ? 100 : 150"
              :disabled="saving"
          /></label>
          <label
            >Mô tả
            <div class="desc-wrap">
              <textarea
                v-model="form.description"
                :maxlength="categoriesMode ? 255 : 5000"
                rows="3"
                :disabled="saving"
              />
              <!-- <button v-if="!categoriesMode" type="button" class="manager-button ai-desc-btn" :disabled="saving || aiSuggesting || !form.name.trim()" @click="suggestDescription">{{ aiSuggesting ? 'AI đang viết…' : 'AI gợi ý mô tả' }}</button> -->
            </div></label
          >
          <template v-if="!categoriesMode">
            <label
              >Danh mục<select
                v-model.number="form.category_id"
                required
                :disabled="saving"
              >
                <option :value="0" disabled>Chọn danh mục</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">
                  {{ c.name }}{{ c.is_active ? "" : " (đã ẩn)" }}
                </option>
              </select></label
            >
            <p v-if="!categories.length" class="help">
              Hãy tạo danh mục trước khi thêm món.
            </p>
            <div class="form-grid">
              <label
                >Giá bán (đ)<input
                  v-model.number="form.price"
                  type="number"
                  min="0"
                  max="9999999999.99"
                  step="0.01"
                  required
                  :disabled="saving" /></label
              ><label
                >Giá vốn (đ)<input
                  v-model.number="form.cost_price"
                  type="number"
                  min="0"
                  max="9999999999.99"
                  step="0.01"
                  required
                  :disabled="saving" /></label
              ><label
                >Thời gian chế biến (phút)<input
                  v-model.number="form.preparation_minutes"
                  type="number"
                  min="0"
                  max="1440"
                  required
                  :disabled="saving" /></label
              ><label
                >Độ cay mặc định<select
                  v-model.number="form.spicy_level"
                  :disabled="saving"
                >
                  <option v-for="n in 8" :key="n" :value="n - 1">
                    {{ n === 1 ? "Không cay" : "Cấp " + (n - 1) }}
                  </option>
                </select></label
              ><label
                >Kích cỡ<select v-model="form.size" :disabled="saving">
                  <option :value="null">Không phân loại</option>
                  <option value="SMALL">Nhỏ</option>
                  <option value="LARGE">Lớn</option>
                </select></label
              >
            </div>
            <label
              >Ảnh món ăn<input
                type="file"
                accept="image/jpeg,image/png,image/webp"
                :disabled="saving"
                @change="chooseImage"
            /></label>
            <p class="help">JPG, PNG hoặc WebP, tối đa 5 MB.</p>
            <img
              v-if="previewImage || form.image_url"
              class="preview"
              :src="previewImage || form.image_url || ''"
              alt="Ảnh món ăn xem trước"
            /><button
              v-if="previewImage || form.image_url"
              type="button"
              :disabled="saving"
              @click="removeImage"
            >
              Bỏ ảnh
            </button>
            <label class="check"
              ><input
                v-model="form.is_available"
                type="checkbox"
                :disabled="saving"
              />
              Cho phép bán món</label
            >
            <section class="recipe-block">
              <div class="recipe-block__head">
                <strong>Công thức món ăn</strong>
                <small
                  >Nguyên liệu &amp; định lượng để tính food cost, trừ
                  kho.</small
                >
              </div>
              <div v-if="recipeLoading" class="help">Đang tải nguyên liệu…</div>
              <template v-else>
                <div v-if="recipeLines.length" class="recipe-lines">
                  <div
                    v-for="line in recipeLines"
                    :key="line.ingredient_id"
                    class="recipe-line"
                  >
                    <span class="recipe-line__name"
                      >{{ line.name }}<small>{{ line.code }}</small></span
                    >
                    <input
                      v-model.number="line.quantity_required"
                      type="number"
                      min="1"
                      step="1"
                      :disabled="saving"
                      :aria-label="`Định lượng ${line.name}`"
                    />
                    <span class="recipe-line__unit">{{ line.unit }}</span>
                    <button
                      type="button"
                      class="manager-button"
                      :disabled="saving"
                      @click="removeRecipeLine(line.ingredient_id)"
                    >
                      Xoá
                    </button>
                  </div>
                </div>
                <p v-else class="help">
                  Chưa có nguyên liệu nào. Thêm bên dưới để hoàn thiện công
                  thức.
                </p>
                <div class="recipe-add">
                  <select
                    v-model.number="recipePick.ingredient_id"
                    :disabled="saving"
                    aria-label="Chọn nguyên liệu"
                  >
                    <option :value="0" disabled>Chọn nguyên liệu…</option>
                    <option
                      v-for="ing in availableIngredients"
                      :key="ing.id"
                      :value="ing.id"
                    >
                      {{ ing.name }} ({{ ing.unit }})
                    </option>
                  </select>
                  <input
                    v-model.number="recipePick.quantity"
                    type="number"
                    min="1"
                    step="1"
                    :disabled="saving"
                    aria-label="Định lượng"
                    placeholder="SL"
                  />
                  <button
                    type="button"
                    class="manager-button"
                    :disabled="saving || !recipePick.ingredient_id"
                    @click="addRecipeLine"
                  >
                    Thêm
                  </button>
                </div>
                <p class="help">
                  Định lượng theo đơn vị tồn kho của nguyên liệu. Công thức được
                  lưu cùng món ăn.
                </p>
              </template>
            </section>
          </template>
          <label v-else
            >Thứ tự hiển thị<input
              v-model.number="form.sort_order"
              type="number"
              min="0"
              max="65535"
              required
              :disabled="saving"
          /></label>
          <label class="check"
            ><input
              v-model="form.is_active"
              type="checkbox"
              :disabled="saving"
            />
            Hiển thị {{ categoriesMode ? "danh mục" : "món ăn" }}</label
          >
          <p class="help">
            {{
              categoriesMode
                ? "Ẩn danh mục sẽ ẩn các món thuộc danh mục trên thực đơn khách hàng."
                : "Ẩn hoặc ngừng bán để ngưng sử dụng món; lịch sử đơn hàng vẫn được giữ lại."
            }}
          </p>
        </div>
        <footer>
          <button
            type="button"
            class="manager-button"
            :disabled="saving"
            @click="close"
          >
            Hủy</button
          ><button
            class="manager-button primary"
            :disabled="saving || (!categoriesMode && !form.category_id)"
          >
            {{ saving ? "Đang lưu…" : "Lưu thay đổi" }}
          </button>
        </footer>
      </form>
    </dialog>
  </div>
</template>
<script setup lang="ts">
import { beginRead } from "@/utils/realtime";
const liveReads = {};
import { computed, onMounted, onUnmounted, reactive, ref, watch } from "vue";
import { RouterLink, useRoute } from "vue-router";
import apiClient from "@/api/client";
interface Row {
  id: number;
  name: string;
  description: string | null;
  is_active: boolean;
  category_id?: number;
  category?: string;
  price?: number;
  cost_price?: number;
  is_available?: boolean;
  is_featured?: boolean;
  is_best_seller?: boolean;
  image_url?: string | null;
  preparation_minutes?: number;
  spicy_level?: number;
  size?: "SMALL" | "LARGE" | null;
  sort_order?: number;
  menu_items_count?: number;
}
const route = useRoute(),
  categoriesMode = computed(() => route.path.endsWith("/categories"));
const rows = ref<Row[]>([]),
  categories = ref<Row[]>([]),
  catalogTotal = ref(0),
  catalogActive = ref(0),
  menuResultCount = ref(0),
  loading = ref(false),
  error = ref(""),
  actionError = ref(""),
  formError = ref(""),
  saving = ref(false);
const search = ref(""),
  categoryFilter = ref<number | "">(""),
  status = ref("all"),
  page = ref(1),
  pageSize = 15;
const dialog = ref<HTMLDialogElement>(),
  editingId = ref<number | null>(null),
  file = ref<File | null>(null),
  previewImage = ref("");
const curationUpdating = ref<string[]>([]);
const aiSuggesting = ref(false);
interface RecipeLineDraft {
  ingredient_id: number;
  name: string;
  code: string;
  unit: string;
  quantity_required: number;
}
const recipeLines = ref<RecipeLineDraft[]>([]);
const recipeLoading = ref(false);
const recipePick = reactive<{ ingredient_id: number; quantity: number }>({
  ingredient_id: 0,
  quantity: 1,
});
const ingredientOptions = ref<
  Array<{ id: number; name: string; code: string; unit: string }>
>([]);
const availableIngredients = computed(() =>
  ingredientOptions.value.filter(
    (ing) => !recipeLines.value.some((l) => l.ingredient_id === ing.id),
  ),
);
const defaults = () => ({
  name: "",
  description: "",
  category_id: 0,
  price: 0,
  cost_price: 0,
  is_active: true,
  is_available: true,
  image_url: null as string | null,
  preparation_minutes: 15,
  spicy_level: 0,
  size: null as "SMALL" | "LARGE" | null,
  sort_order: 0,
});
const form = reactive(defaults());
const filtered = computed(() =>
  rows.value.filter(
    (r) =>
      r.name
        .toLocaleLowerCase("vi")
        .includes(search.value.trim().toLocaleLowerCase("vi")) &&
      (!categoryFilter.value ||
        categoriesMode.value ||
        r.category_id === categoryFilter.value) &&
      (status.value === "all" ||
        (status.value === "active"
          ? r.is_active
          : status.value === "hidden"
            ? !r.is_active
            : !r.is_available)),
  ),
);
const resultCount = computed(() => categoriesMode.value ? filtered.value.length : menuResultCount.value);
const paged = computed(() =>
  categoriesMode.value
    ? filtered.value.slice((page.value - 1) * pageSize, page.value * pageSize)
    : rows.value,
);
const money = (n: number) => n.toLocaleString("vi-VN") + " đ";
let requestId = 0;
async function load(refreshCategories = true) {
  const id = ++requestId;
  loading.value = true;
  error.value = "";
  const fresh = beginRead(liveReads, "list", false);
  try {
    const categoryList = categoriesMode.value;
    const [menu, categoryResponse] = await Promise.all([
      categoryList
        ? Promise.resolve(null)
        : apiClient.get<{
            data: Row[];
            meta: { total: number; catalog_total: number; catalog_active: number };
          }>("/staff/dashboard/menu-items", {
            params: {
              page: page.value,
              per_page: pageSize,
              search: search.value.trim(),
              category_id: categoryFilter.value || undefined,
              status: status.value,
            },
          }),
      refreshCategories || categoryList || !categories.value.length
        ? apiClient.get<{ data: Row[] }>("/staff/dashboard/categories")
        : Promise.resolve(null),
    ]);
    if (!fresh() || id !== requestId) return;
    if (categoryResponse) categories.value = categoryResponse.data.data;
    if (menu) {
      const { data, meta } = menu.data;
      const lastPage = Math.max(1, Math.ceil(meta.total / pageSize));
      if (page.value > lastPage) {
        page.value = lastPage;
        return;
      }
      rows.value = data;
      menuResultCount.value = meta.total;
      catalogTotal.value = meta.catalog_total;
      catalogActive.value = meta.catalog_active;
    } else {
      rows.value = categories.value;
    }
  } catch (refreshError) {
    if (id === requestId)
      error.value = "Không tải được dữ liệu. Vui lòng bấm Làm mới.";
  } finally {
    if (id === requestId) loading.value = false;
  }
}
function clearFile() {
  if (previewImage.value) URL.revokeObjectURL(previewImage.value);
  previewImage.value = "";
  file.value = null;
}
function edit(row?: Row) {
  editingId.value = row?.id ?? null;
  Object.assign(form, defaults(), row || {}, {
    description: row?.description || "",
  });
  clearFile();
  formError.value = "";
  aiSuggesting.value = false;
  recipePick.ingredient_id = 0;
  recipePick.quantity = 1;
  recipeLines.value = [];
  recipeLoading.value = false;
  dialog.value?.showModal();
  if (!categoriesMode.value) {
    void loadIngredientOptions();
    if (row) void loadRecipe(row.id);
  }
}
async function loadIngredientOptions() {
  if (ingredientOptions.value.length) return;
  try {
    const res = await apiClient.get<{
      data: Array<{ id: number; name: string; code: string; unit: string }>;
    }>("/staff/manager/ingredients", {
      params: { is_active: 1, per_page: 100 },
    });
    ingredientOptions.value = res.data.data;
  } catch {
    ingredientOptions.value = [];
  }
}
async function loadRecipe(menuItemId: number) {
  recipeLoading.value = true;
  try {
    const res = await apiClient.get<{
      data: {
        lines: Array<{
          ingredient_id: number;
          ingredient_name?: string;
          ingredient_code?: string;
          ingredient_unit?: string;
          quantity_required: number;
        }>;
      };
    }>(`/staff/manager/menu-items/${menuItemId}/recipe`);
    recipeLines.value = res.data.data.lines.map((l) => ({
      ingredient_id: l.ingredient_id,
      name: l.ingredient_name || `#${l.ingredient_id}`,
      code: l.ingredient_code || "",
      unit: l.ingredient_unit || "",
      quantity_required: Number(l.quantity_required),
    }));
  } catch {
    recipeLines.value = [];
  } finally {
    recipeLoading.value = false;
  }
}
function addRecipeLine() {
  const ing = ingredientOptions.value.find(
    (x) => x.id === recipePick.ingredient_id,
  );
  if (!ing) return;
  recipeLines.value.push({
    ingredient_id: ing.id,
    name: ing.name,
    code: ing.code,
    unit: ing.unit,
    quantity_required: Math.max(1, Math.round(recipePick.quantity || 1)),
  });
  recipePick.ingredient_id = 0;
  recipePick.quantity = 1;
}
function removeRecipeLine(ingredientId: number) {
  recipeLines.value = recipeLines.value.filter(
    (l) => l.ingredient_id !== ingredientId,
  );
}
async function saveRecipe(menuItemId: number) {
  if (!recipeLines.value.length) return;
  await apiClient.put(`/staff/manager/menu-items/${menuItemId}/recipe`, {
    lines: recipeLines.value.map((l) => ({
      ingredient_id: l.ingredient_id,
      quantity_required: Math.max(1, Math.round(l.quantity_required)),
      waste_factor: 1,
    })),
  });
}
async function suggestDescription() {
  if (aiSuggesting.value || !form.name.trim()) return;
  aiSuggesting.value = true;
  formError.value = "";
  try {
    const res = await apiClient.post<{ data: { description: string } }>(
      "/staff/dashboard/menu-items/description-suggestion",
      {
        name: form.name.trim(),
        category_id: form.category_id || null,
        price: form.price,
        spicy_level: form.spicy_level,
        ingredient_names: recipeLines.value.map((l) => l.name),
        current: form.description,
      },
    );
    form.description = res.data.data.description;
  } catch (e: any) {
    formError.value =
      e?.response?.data?.message || "AI chưa tạo được mô tả. Vui lòng thử lại.";
  } finally {
    aiSuggesting.value = false;
  }
}
function close() {
  if (!saving.value) {
    dialog.value?.close();
    clearFile();
  }
}
function cancelDialog(e: Event) {
  if (saving.value) e.preventDefault();
  else clearFile();
}
function backdrop(e: MouseEvent) {
  if (e.target === dialog.value) close();
}
function removeImage() {
  clearFile();
  form.image_url = null;
}
function chooseImage(e: Event) {
  const input = e.target as HTMLInputElement;
  const selected = input.files?.[0];
  input.value = "";
  if (!selected) return;
  if (
    selected.size > 5 * 1024 * 1024 ||
    !["image/jpeg", "image/png", "image/webp"].includes(selected.type)
  ) {
    formError.value = "Chọn ảnh JPG, PNG hoặc WebP không quá 5 MB.";
    return;
  }
  clearFile();
  file.value = selected;
  previewImage.value = URL.createObjectURL(selected);
  formError.value = "";
}
async function save() {
  if (saving.value) return;
  saving.value = true;
  formError.value = "";
  try {
    if (file.value) {
      const body = new FormData();
      body.append("image", file.value);
      form.image_url = (
        await apiClient.post<{ data: { url: string } }>(
          "/staff/dashboard/menu-images",
          body,
          { headers: { "Content-Type": "multipart/form-data" } },
        )
      ).data.data.url;
      clearFile();
    }
    const payload = categoriesMode.value
      ? {
          name: form.name.trim(),
          description: form.description,
          sort_order: form.sort_order,
          is_active: form.is_active,
        }
      : { ...form, name: form.name.trim() };
    const url =
      "/staff/dashboard/" +
      (categoriesMode.value ? "categories" : "menu-items");
    let savedId = editingId.value;
    if (editingId.value)
      await apiClient.patch(url + "/" + editingId.value, payload);
    else
      savedId = (await apiClient.post<{ data: { id: number } }>(url, payload))
        .data.data.id;
    if (!categoriesMode.value && savedId) await saveRecipe(savedId);
    dialog.value?.close();
    clearFile();
    await load();
  } catch (e: any) {
    formError.value =
      Object.values(e?.response?.data?.errors || {})
        .flat()
        .join(" ") ||
      e?.response?.data?.message ||
      "Không lưu được. Vui lòng thử lại.";
  } finally {
    saving.value = false;
  }
}
function isCurationUpdating(rowId: number): boolean {
  return curationUpdating.value.some((pending) =>
    pending.startsWith(`${rowId}:`),
  );
}
async function toggleCuration(
  row: Row,
  field: "is_featured" | "is_best_seller",
) {
  const key = `${row.id}:${field}`;
  if (isCurationUpdating(row.id)) return;
  curationUpdating.value.push(key);
  actionError.value = "";
  try {
    const response = await apiClient.patch<{ data: Row }>(
      `/staff/dashboard/menu-items/${row.id}`,
      { [field]: !row[field] },
    );
    const index = rows.value.findIndex((item) => item.id === row.id);
    if (index >= 0) rows.value[index] = response.data.data;
  } catch (e: any) {
    actionError.value =
      e?.response?.data?.message ||
      "Không cập nhật được trạng thái món. Vui lòng thử lại.";
  } finally {
    curationUpdating.value = curationUpdating.value.filter(
      (pending) => pending !== key,
    );
  }
}
watch([search, status, categoryFilter], () => (page.value = 1), { flush: "sync" });
watch(
  () => route.path,
  () => {
    close();
    page.value = 1;
    search.value = "";
    status.value = "all";
  },
  { flush: "sync" },
);
watch(
  [() => route.path, page, search, status, categoryFilter],
  ([path, , term], [previousPath, , previousTerm], onCleanup) => {
    if (path !== previousPath) {
      void load();
    } else if (!categoriesMode.value) {
      if (term === previousTerm) {
        void load(false);
        return;
      }
      requestId++;
      loading.value = true;
      const timer = window.setTimeout(() => void load(false), 250);
      onCleanup(() => window.clearTimeout(timer));
    }
  },
);
onMounted(() => void load());
onUnmounted(() => {
  requestId++;
  clearFile();
});
</script>
<style scoped>
.catalog {
  display: flex;
  flex-direction: column;
  gap: 18px;
}
.summary,
.filters,
.pagination {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 16px;
}
.summary {
  padding: 18px;
  background: #eaf2ed;
  border-radius: 10px;
  font-size: 14px;
}
.summary a {
  margin-left: auto;
  color: #245440;
}
.filters input {
  flex: 1;
}
.catalog-table {
  overflow-x: auto;
  background: white;
  border: 1px solid var(--color-border);
  border-radius: 12px;
}
table {
  width: 100%;
  min-width: 980px;
  border-collapse: collapse;
  font-size: 13px;
}
th,
td {
  text-align: left;
  padding: 16px;
  border-bottom: 1px solid #edf1ee;
}
th {
  background: var(--color-brand-soft);
  color: #63736b;
  font-size: 12px;
}
td:nth-child(3) {
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}
.item-name {
  display: flex;
  gap: 12px;
  align-items: center;
  max-width: 360px;
}
.item-name img {
  width: 64px;
  height: 56px;
  object-fit: cover;
  border-radius: 8px;
}
.item-name small {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  color: #64748b;
  margin-top: 5px;
}
.status {
  white-space: nowrap;
  padding: 5px 8px;
  border-radius: 5px;
  background: #eaf5ee;
  color: #166534;
  font-size: 12px;
}
.status.muted {
  background: #f1f5f9;
  color: #64748b;
}
.curation-toggle {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  min-height: 44px;
  white-space: nowrap;
  cursor: pointer;
}
.curation-toggle input {
  width: 20px;
  height: 20px;
  accent-color: var(--color-brand-action);
  cursor: pointer;
}
.curation-toggle input:focus-visible {
  outline: 3px solid var(--color-brand-action);
  outline-offset: 2px;
}
.curation-toggle input:disabled {
  cursor: wait;
}
.pagination {
  justify-content: flex-end;
  font-size: 13px;
}
input,
select,
textarea {
  padding: 11px;
  border: 1px solid var(--color-border-strong);
  border-radius: 7px;
  font: inherit;
  box-sizing: border-box;
  min-width: 0;
}
.primary {
  background: var(--color-brand-action);
  color: white;
}
dialog {
  width: min(640px, calc(100% - 32px));
  max-height: 90vh;
  padding: 0;
  border: 0;
  border-radius: 14px;
  color: var(--color-text);
  font: 14px var(--font-ui);
}
dialog::backdrop {
  background: #10261dc0;
}
dialog header,
dialog footer {
  padding: 18px 24px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 14px;
  border-bottom: 1px solid #e2e8f0;
}
dialog header h3 {
  margin: 0;
}
dialog footer {
  justify-content: flex-end;
  border-top: 1px solid #e2e8f0;
}
dialog button {
  cursor: pointer;
}
dialog header button {
  border: 0;
  background: none;
  color: #64748b;
}
.form-body {
  padding: 24px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.form-body label {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.form-grid {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
}
.form-body .check {
  flex-direction: row;
  align-items: center;
}
.check input {
  accent-color: #245440;
}
.help {
  color: #64748b;
  font-size: 12px;
  margin: 0;
  line-height: 1.6;
}
.preview {
  width: 160px;
  height: 110px;
  object-fit: cover;
  border-radius: 8px;
}
.desc-wrap {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.ai-desc-btn {
  align-self: flex-start;
}
.recipe-block {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 14px;
  border: 1px solid var(--color-border);
  border-radius: 10px;
  background: #fbfdfb;
}
.recipe-block__head {
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.recipe-block__head small {
  color: #64748b;
}
.recipe-lines {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.recipe-line {
  display: grid;
  grid-template-columns: 1fr 110px 60px auto;
  align-items: center;
  gap: 8px;
}
.recipe-line__name {
  display: flex;
  flex-direction: column;
}
.recipe-line__name small {
  color: #64748b;
  font-size: 11px;
}
.recipe-line__unit {
  color: #64748b;
  font-size: 13px;
}
.recipe-add {
  display: grid;
  grid-template-columns: 1fr 100px auto;
  gap: 8px;
  align-items: center;
}
@media (max-width: 550px) {
  .recipe-line {
    grid-template-columns: 1fr 90px 50px auto;
  }
  .recipe-add {
    grid-template-columns: 1fr;
  }
}
@media (max-width: 550px) {
  .form-grid {
    grid-template-columns: 1fr;
  }
  .filters input {
    width: 100%;
  }
  .summary a {
    margin-left: 0;
  }
}
</style>
