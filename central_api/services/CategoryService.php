<?php
/**
 * CategoryService
 * 
 * لایه منطق کسب‌وکار برای مدیریت دسته‌بندی‌ها.
 * با پشتیبانی از:
 * ۱. ساختار درختی و سلسله‌مراتبی
 * ۲. انتقال محصولات بین شاخه‌ها (از دسته اصلی به زیرمجموعه‌ها یا بالعکس)
 * ۳. تغییر والد دسته و سازماندهی مجدد ساختار دسته‌بندی‌ها
 * ۴. مدیریت متادیتای پیشرفته سئو و هماهنگی با ووکامرس
 */
require_once __DIR__ . '/../repositories/CategoryRepository.php';
require_once __DIR__ . '/../repositories/CategoryTagRepository.php';
require_once __DIR__ . '/../models/Category.php';

class CategoryService {
    private PDO $db;
    private CategoryRepository $categoryRepository;
    private CategoryTagRepository $categoryTagRepository;

    public function __construct($db) {
        $this->db = $db;
        $this->categoryRepository = new CategoryRepository($db);
        $this->categoryTagRepository = new CategoryTagRepository($db);
    }

    /**
     * اعتبارسنجی JSON قانون SKU (به‌ویژه category_code روی دسته‌های ریشه و عدم تداخل با برندها)
     *
     * @return string|null پیام خطا یا null در صورت معتبر بودن
     */
    private function validateSkuFormatRule(?string $skuFormatRule, ?int $parentId, ?int $excludeCategoryId = null): ?string {
        if ($skuFormatRule === null || trim($skuFormatRule) === '') {
            return null;
        }
        $decoded = json_decode($skuFormatRule, true);
        if (!is_array($decoded)) {
            return "فرمت JSON قانون ساخت SKU نامعتبر است.";
        }
        if (isset($decoded['category_code']) && trim((string)$decoded['category_code']) !== '') {
            $code = strtoupper(trim((string)$decoded['category_code']));
            if ($parentId !== null && $parentId > 0) {
                return "کد دسته‌بندی (category_code) فقط برای دسته‌های ریشه (بدون والد) مجاز است.";
            }
            if (!preg_match('/^[A-Z0-9]{1,5}$/', $code)) {
                return "کد دسته‌بندی (category_code) باید فقط شامل حروف بزرگ انگلیسی و عدد (حداکثر ۵ کاراکتر) باشد.";
            }
            $stmtBrand = $this->db->prepare("SELECT COUNT(*) FROM brands WHERE UPPER(code) = :code");
            $stmtBrand->execute([':code' => $code]);
            if ((int)$stmtBrand->fetchColumn() > 0) {
                return "کد دسته‌بندی '{$code}' با کد یکی از برندهای موجود تداخل دارد.";
            }
            $allCats = $this->categoryRepository->findAll(false);
            foreach ($allCats as $cat) {
                if ($excludeCategoryId !== null && (int)$cat['id'] === $excludeCategoryId) {
                    continue;
                }
                if (empty($cat['sku_format_rule'])) {
                    continue;
                }
                $otherRule = json_decode($cat['sku_format_rule'], true);
                if (is_array($otherRule) && !empty($otherRule['category_code']) && strtoupper(trim((string)$otherRule['category_code'])) === $code) {
                    return "کد دسته‌بندی '{$code}' قبلاً برای دسته '{$cat['name']}' ثبت شده است.";
                }
            }
        }
        return null;
    }

    /**
     * دریافت لیست ساده تمام دسته‌بندی‌ها
     */
    public function getAllCategories(bool $onlyActive = false) {
        return $this->categoryRepository->findAll($onlyActive);
    }

    /**
     * دریافت ساختار درختی کامل دسته‌بندی‌ها به همراه زیردسته‌ها (Hierarchy Tree)
     */
    public function getCategoryTree(?int $rootParentId = null, bool $onlyActive = false) {
        return $this->categoryRepository->getCategoryTree($rootParentId, $onlyActive);
    }

    /**
     * دریافت اطلاعات یک دسته‌بندی با شناسه
     */
    public function getCategoryById(int $id) {
        return $this->categoryRepository->findById($id);
    }

    /**
     * دریافت شناسه یک دسته‌بندی به همراه تمام زیردسته‌های آن
     */
    public function getCategoryIdsWithDescendants(int $categoryId): array {
        if ($categoryId <= 0) {
            return [];
        }
        $descendants = $this->categoryRepository->getDescendantIds($categoryId);
        return array_values(array_unique(array_map('intval', array_merge([$categoryId], $descendants))));
    }

    /**
     * گسترش لیست شناسه‌های دسته‌بندی (مثلا برای RBAC) شامل تمام زیردسته‌ها
     */
    public function expandCategoryIdsWithDescendants(array $categoryIds): array {
        $expanded = [];
        foreach ($categoryIds as $id) {
            $id = (int)$id;
            if ($id <= 0) continue;
            $expanded[] = $id;
            $descendants = $this->categoryRepository->getDescendantIds($id);
            foreach ($descendants as $dId) {
                $expanded[] = (int)$dId;
            }
        }
        return array_values(array_unique($expanded));
    }

    /**
     * دریافت شناسه‌های تمام اجداد یک دسته‌بندی (از ریشه تا والد مستقیم)
     */
    public function getAncestorIds(int $categoryId): array {
        if ($categoryId <= 0) {
            return [];
        }
        $ancestors = $this->categoryRepository->getAncestors($categoryId);
        return array_values(array_unique(array_map(fn($a) => (int)$a['id'], $ancestors)));
    }

    /**
     * دریافت اطلاعات تفصیلی یک دسته‌بندی شامل:
     * - اطلاعات اصلی دسته
     * - مسیر اجداد (Breadcrumb)
     * - زیردسته‌های مستقیم (Children)
     * - تگ‌های فیلتر اختصاصی و ارث‌بری شده از دسته‌های والد
     * - تعداد محصولات موجود
     */
    /**
     * تنظیمات پیش‌فرض و نسخه‌دار فرم محصول (سازگاری کامل با دسته‌های قدیمی با form_schema = NULL)
     */
    public function getDefaultFormSchema(): array {
        return [
            'schema_version' => 1,
            'default_product_mode' => 'variable', // 'variable' | 'simple'
            'size' => [
                'mode' => 'required', // 'required' | 'optional' | 'none'
                'label' => 'سایز',
                'placeholder' => 'مثلا: 40*41*42 یا 40,41,42',
                'presets' => []
            ],
            'gender' => [
                'enabled' => true,
                'selection' => 'single', // 'single' | 'multi'
                'required' => false,
                'default' => '',
                'options' => ['آقایان', 'بانوان', 'اسپورت']
            ],
            'age_group' => [
                'enabled' => true,
                'selection' => 'single', // 'single' | 'multi'
                'required' => false,
                'default' => '',
                'options' => ['بزرگسال', 'نوجوان', 'بچه گانه', 'نوپا']
            ],
            'pricing' => [
                'default_profit_margin' => 80
            ],
            'facet_groups' => [],
            'custom_fields' => []
        ];
    }

    /**
     * نرمال‌سازی مقدار form_schema دریافتی (رشته JSON یا آرایه/آبجکت -> رشته JSON یا null)
     */
    private function normalizeFormSchemaInput(mixed $raw): ?string {
        if ($raw === null) return null;
        if (is_array($raw) || is_object($raw)) {
            $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE);
            return $encoded !== false ? $encoded : null;
        }
        $trimmed = trim((string)$raw);
        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * اعتبارسنجی ساختار JSON فرم‌ساز دسته‌بندی
     */
    private function validateFormSchema(?string $formSchema): ?string {
        if ($formSchema === null || trim($formSchema) === '') {
            return null;
        }
        $decoded = json_decode($formSchema, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return "ساختار JSON تنظیمات فرم محصول (form_schema) نامعتبر است.";
        }
        if (isset($decoded['default_product_mode']) && !in_array($decoded['default_product_mode'], ['variable', 'simple'], true)) {
            return "مقدار default_product_mode فقط می‌تواند variable یا simple باشد.";
        }
        if (isset($decoded['size']['mode']) && !in_array($decoded['size']['mode'], ['required', 'optional', 'none'], true)) {
            return "مقدار size.mode فقط می‌تواند required، optional یا none باشد.";
        }
        foreach (['gender', 'age_group'] as $fieldKey) {
            if (isset($decoded[$fieldKey]['selection']) && !in_array($decoded[$fieldKey]['selection'], ['single', 'multi'], true)) {
                return "مقدار {$fieldKey}.selection فقط می‌تواند single یا multi باشد.";
            }
        }
        if (isset($decoded['custom_fields']) && is_array($decoded['custom_fields'])) {
            foreach ($decoded['custom_fields'] as $cf) {
                if (isset($cf['type']) && !in_array($cf['type'], ['text', 'number', 'select', 'multiselect'], true)) {
                    return "نوع فیلد اختصاصی ({$cf['type']}) نامعتبر است.";
                }
            }
        }
        return null;
    }

    /**
     * ادغام عمیق بخش‌های اسکیمای فرم (آرایه‌های ترتیبی مانند options/presets/custom_fields جایگزین می‌شوند)
     */
    private function mergeFormSchemaArrays(array $base, array $override): array {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $isAssocOverride = array_keys($value) !== range(0, count($value) - 1);
                $isAssocBase = array_keys($base[$key]) !== range(0, count($base[$key]) - 1);
                if ($isAssocOverride && $isAssocBase) {
                    $base[$key] = $this->mergeFormSchemaArrays($base[$key], $value);
                } else {
                    $base[$key] = $value;
                }
            } else {
                $base[$key] = $value;
            }
        }
        return $base;
    }

    /**
     * محاسبه اسکیمای موثر فرم محصول با ارث‌بری از ریشه تا دسته هدف
     */
    public function resolveEffectiveFormSchema(int $categoryId): ?array {
        $target = $this->categoryRepository->findById($categoryId);
        if (!$target) {
            return null;
        }

        $effective = $this->getDefaultFormSchema();
        $ancestors = $this->categoryRepository->getAncestors($categoryId);
        $chain = array_merge($ancestors, [$target]);

        $sourceId = null;
        foreach ($chain as $node) {
            $raw = $node['form_schema'] ?? null;
            if (!is_string($raw) || trim($raw) === '') continue;
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $effective = $this->mergeFormSchemaArrays($effective, $decoded);
                $sourceId = (int)$node['id'];
            }
        }

        $ownRaw = $target['form_schema'] ?? null;
        $ownDecoded = null;
        if (is_string($ownRaw) && trim($ownRaw) !== '') {
            $tmp = json_decode($ownRaw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($tmp)) {
                $ownDecoded = $tmp;
            }
        }

        return [
            'schema' => $effective,
            'is_inherited' => ($ownDecoded === null),
            'source_category_id' => $sourceId,
            'own_form_schema' => $ownDecoded
        ];
    }

    public function getCategoryDetails(int $id) {
        $category = $this->categoryRepository->findById($id);
        if (!$category) {
            return null;
        }

        // ۱. دریافت اجداد برای محاسبه ارث‌بری تگ‌ها و ساخت مسیر
        $ancestors = $this->categoryRepository->getAncestors($id);
        $ancestorIds = array_map(fn($a) => (int)$a['id'], $ancestors);

        // ۲. تگ‌های متصل همراه با وضعیت ارث‌بری
        $tags = $this->categoryTagRepository->findTagsWithInheritance($id, $ancestorIds);

        // ۳. گروه‌بندی تگ‌ها بر اساس نوع (gender, style, usage, etc.) برای فیلترهای Faceted
        $groupedTags = [];
        foreach ($tags as $tag) {
            $type = $tag['tag_type'] ?: 'other';
            $groupedTags[$type][] = $tag;
        }

        // ۴. زیردسته‌های مستقیم
        $children = $this->categoryRepository->findChildren($id);

        // ۵. آمار محصولات
        $directProductCount = $this->categoryRepository->getProductCount($id, false);
        $totalProductCount = $this->categoryRepository->getProductCount($id, true);

        return [
            "category" => $category,
            "ancestors" => $ancestors,
            "children" => $children,
            "tags" => $tags,
            "tags_grouped" => $groupedTags,
            "product_count_direct" => $directProductCount,
            "product_count_total" => $totalProductCount,
            "form_schema_effective" => $this->resolveEffectiveFormSchema($id)
        ];
    }

    /**
     * ایجاد دسته‌بندی جدید
     */
    public function createCategory(stdClass $data) {
        if ($this->categoryRepository->findByName($data->name)) {
            return ["error" => "دسته‌بندی با این نام از قبل وجود دارد."];
        }

        // بررسی یکتا بودن slug در صورت ارسال
        $slug = !empty($data->slug) ? $this->sanitizeSlug($data->slug) : $this->generateSlugFromName($data->name);
        if (!empty($slug) && $this->categoryRepository->findBySlug($slug)) {
            return ["error" => "آدرس slug '{$slug}' قبلاً برای دسته‌بندی دیگری ثبت شده است."];
        }

        // اعتبارسنجی parent_id
        $parentId = null;
        if (isset($data->parent_id) && $data->parent_id !== null && (int)$data->parent_id > 0) {
            $parentCat = $this->categoryRepository->findById((int)$data->parent_id);
            if (!$parentCat) {
                return ["error" => "دسته‌بندی والد با شناسه {$data->parent_id} یافت نشد."];
            }
            $parentId = (int)$data->parent_id;
        }

        $skuFormatRule = $data->sku_format_rule ?? null;
        $skuRuleError = $this->validateSkuFormatRule($skuFormatRule, $parentId, null);
        if ($skuRuleError !== null) {
            return ["error" => $skuRuleError];
        }

        $formSchema = $this->normalizeFormSchemaInput(property_exists($data, 'form_schema') ? $data->form_schema : null);
        $formSchemaError = $this->validateFormSchema($formSchema);
        if ($formSchemaError !== null) {
            return ["error" => $formSchemaError];
        }

        $category = new Category();
        $category->parent_id = $parentId;
        $category->name = trim($data->name);
        $category->title_prefix = isset($data->title_prefix) && trim((string)$data->title_prefix) !== '' ? trim((string)$data->title_prefix) : null;
        $category->short_prefix = isset($data->short_prefix) && trim((string)$data->short_prefix) !== '' ? trim((string)$data->short_prefix) : null;
        $category->slug = $slug;
        $category->sort_order = isset($data->sort_order) ? (int)$data->sort_order : 0;
        $category->is_active = isset($data->is_active) ? (int)$data->is_active : 1;
        $category->meta_title = $data->meta_title ?? null;
        $category->meta_description = $data->meta_description ?? null;
        $category->category_description = $data->category_description ?? null;
        $category->seo_noindex = isset($data->seo_noindex) ? (int)$data->seo_noindex : 0;
        $category->woo_category_id = isset($data->woo_category_id) ? (int)$data->woo_category_id : null;
        $category->sku_format_rule = $skuFormatRule;
        $category->shipping_matrix = $data->shipping_matrix ?? null;
        $category->form_schema = $formSchema;

        $created = $this->categoryRepository->create($category);

        // در صورت ارسال لیست تگ‌های اولیه برای این دسته
        if ($created && isset($data->tag_ids) && is_array($data->tag_ids)) {
            $this->categoryTagRepository->syncCategoryTags($created->id, $data->tag_ids);
        }

        return $created;
    }

    /**
     * ویرایش دسته‌بندی موجود
     */
    public function updateCategory(int $id, stdClass $data) {
        $existing = $this->categoryRepository->findById($id);
        if (!$existing) {
            return ["error" => "دسته‌بندی مورد نظر یافت نشد."];
        }

        // بررسی تکراری نبودن نام
        if (!empty($data->name) && $data->name !== $existing['name']) {
            $duplicate = $this->categoryRepository->findByName($data->name);
            if ($duplicate && (int)$duplicate['id'] !== $id) {
                return ["error" => "دسته‌بندی با نام جدید از قبل وجود دارد."];
            }
        }

        // بررسی slug
        $slug = isset($data->slug) ? $this->sanitizeSlug($data->slug) : $existing['slug'];
        if (!empty($slug) && $slug !== $existing['slug']) {
            $duplicateSlug = $this->categoryRepository->findBySlug($slug);
            if ($duplicateSlug && (int)$duplicateSlug['id'] !== $id) {
                return ["error" => "آدرس slug '{$slug}' قبلاً برای دسته‌بندی دیگری ثبت شده است."];
            }
        }

        // بررسی parent_id جهت جلوگیری از Circular Dependency
        $parentId = $existing['parent_id'] !== null ? (int)$existing['parent_id'] : null;
        if (property_exists($data, 'parent_id')) {
            if ($data->parent_id === null || (int)$data->parent_id === 0) {
                $parentId = null; // تبدیل به ریشه
            } else {
                $newParentId = (int)$data->parent_id;
                if ($newParentId === $id) {
                    return ["error" => "یک دسته‌بندی نمی‌تواند والد خودش باشد."];
                }
                $descendants = $this->categoryRepository->getDescendantIds($id);
                if (in_array($newParentId, $descendants, true)) {
                    return ["error" => "دسته‌بندی والد نمی‌تواند از زیرمجموعه‌ها یا نوادگان همین دسته انتخاب شود."];
                }
                $parentId = $newParentId;
            }
        }

        $skuFormatRule = property_exists($data, 'sku_format_rule') ? $data->sku_format_rule : $existing['sku_format_rule'];
        $skuRuleError = $this->validateSkuFormatRule($skuFormatRule, $parentId, $id);
        if ($skuRuleError !== null) {
            return ["error" => $skuRuleError];
        }

        $formSchema = property_exists($data, 'form_schema')
            ? $this->normalizeFormSchemaInput($data->form_schema)
            : ($existing['form_schema'] ?? null);
        $formSchemaError = $this->validateFormSchema($formSchema);
        if ($formSchemaError !== null) {
            return ["error" => $formSchemaError];
        }

        $category = new Category();
        $category->id = $id;
        $category->parent_id = $parentId;
        $category->name = !empty($data->name) ? trim($data->name) : $existing['name'];
        $category->title_prefix = property_exists($data, 'title_prefix')
            ? (trim((string)$data->title_prefix) !== '' ? trim((string)$data->title_prefix) : null)
            : ($existing['title_prefix'] ?? null);
        $category->short_prefix = property_exists($data, 'short_prefix')
            ? (trim((string)$data->short_prefix) !== '' ? trim((string)$data->short_prefix) : null)
            : ($existing['short_prefix'] ?? null);
        $category->slug = $slug;
        $category->sort_order = isset($data->sort_order) ? (int)$data->sort_order : (int)$existing['sort_order'];
        $category->is_active = isset($data->is_active) ? (int)$data->is_active : (int)$existing['is_active'];
        $category->meta_title = property_exists($data, 'meta_title') ? $data->meta_title : $existing['meta_title'];
        $category->meta_description = property_exists($data, 'meta_description') ? $data->meta_description : $existing['meta_description'];
        $category->category_description = property_exists($data, 'category_description') ? $data->category_description : $existing['category_description'];
        $category->seo_noindex = isset($data->seo_noindex) ? (int)$data->seo_noindex : (int)$existing['seo_noindex'];
        $category->woo_category_id = property_exists($data, 'woo_category_id') ? $data->woo_category_id : $existing['woo_category_id'];
        $category->woo_synced_at = property_exists($data, 'woo_synced_at') ? $data->woo_synced_at : $existing['woo_synced_at'];
        $category->sku_format_rule = $skuFormatRule;
        $category->shipping_matrix = property_exists($data, 'shipping_matrix') ? $data->shipping_matrix : $existing['shipping_matrix'];
        $category->form_schema = $formSchema;

        $updated = $this->categoryRepository->update($category);

        // در صورت ارسال تگ‌ها در بدنه آپدیت
        if ($updated && isset($data->tag_ids) && is_array($data->tag_ids)) {
            $this->categoryTagRepository->syncCategoryTags($id, $data->tag_ids);
        }

        return $updated;
    }

    /**
     * تغییر والد دسته‌بندی (جابجایی شاخه)
     */
    public function changeCategoryParent(int $categoryId, ?int $newParentId) {
        $category = $this->categoryRepository->findById($categoryId);
        if (!$category) {
            return ["error" => "دسته‌بندی با شناسه {$categoryId} یافت نشد."];
        }

        if ($newParentId !== null && $newParentId > 0) {
            if ($newParentId === $categoryId) {
                return ["error" => "یک دسته‌بندی نمی‌تواند والد خودش باشد."];
            }
            $targetParent = $this->categoryRepository->findById($newParentId);
            if (!$targetParent) {
                return ["error" => "دسته‌بندی والد مقصد یافت نشد."];
            }
            $descendants = $this->categoryRepository->getDescendantIds($categoryId);
            if (in_array($newParentId, $descendants, true)) {
                return ["error" => "نمی‌توانید دسته را به یکی از زیرمجموعه‌های خودش منتقل کنید."];
            }
        } else {
            $newParentId = null;
        }

        $ok = $this->categoryRepository->updateParent($categoryId, $newParentId);
        return $ok ? ["success" => true, "message" => "دسته‌بندی با موفقیت جابجا شد."] : ["error" => "خطا در تغییر والد دسته‌بندی."];
    }

    /**
     * انتقال کالاها بین دو دسته‌بندی
     * به عنوان مثال: انتقال کالاهای دسته کیف به کیف دستی، یا کیف ورزشی
     * 
     * @param int $fromCategoryId دسته مبدا
     * @param int $toCategoryId دسته مقصد
     * @param array|null $productIds در صورت مشخص بودن، فقط این کالاها منتقل می‌شوند؛ در غیر این صورت تمام کالاهای دسته مبدا منتقل می‌شوند
     */
    public function moveProducts(int $fromCategoryId, int $toCategoryId, ?array $productIds = null) {
        if ($fromCategoryId === $toCategoryId) {
            return ["error" => "دسته‌بندی مبدا و مقصد یکسان هستند."];
        }

        $fromCat = $this->categoryRepository->findById($fromCategoryId);
        if (!$fromCat) {
            return ["error" => "دسته‌بندی مبدا یافت نشد."];
        }

        $toCat = $this->categoryRepository->findById($toCategoryId);
        if (!$toCat) {
            return ["error" => "دسته‌بندی مقصد یافت نشد."];
        }

        if (!empty($productIds)) {
            $movedCount = $this->categoryRepository->moveProductsByIds($productIds, $toCategoryId);
        } else {
            $movedCount = $this->categoryRepository->moveAllProducts($fromCategoryId, $toCategoryId);
        }

        return [
            "success" => true,
            "moved_count" => $movedCount,
            "from_category" => $fromCat['name'],
            "to_category" => $toCat['name'],
            "message" => "تعداد {$movedCount} کالا با موفقیت از '{$fromCat['name']}' به '{$toCat['name']}' منتقل شدند."
        ];
    }

    /**
     * حذف دسته‌بندی
     */
    public function deleteCategory(int $id) {
        // بررسی وجود کالاها در این دسته قبل از حذف
        $productCount = $this->categoryRepository->getProductCount($id, false);
        if ($productCount > 0) {
            return [
                "error" => "امکان حذف دسته‌بندی وجود ندارد؛ زیرا هنوز {$productCount} کالا در این دسته قرار دارند. ابتدا کالاها را منتقل کنید."
            ];
        }

        // بررسی وجود زیردسته‌ها
        $children = $this->categoryRepository->findChildren($id);
        if (!empty($children)) {
            return [
                "error" => "امکان حذف دسته‌بندی وجود ندارد؛ این دسته دارای " . count($children) . " زیردسته است. ابتدا زیردسته‌ها را حذف یا جابجا کنید."
            ];
        }

        return $this->categoryRepository->delete($id);
    }

    /**
     * ساخت Slug تمیز از نام دسته یا رشته ورودی
     */
    private function sanitizeSlug(string $slug): string {
        $slug = trim($slug);
        $slug = preg_replace('/[^\p{L}\p{Nd}\/_-]+/u', '-', $slug);
        $slug = trim($slug, '-');
        return strtolower($slug);
    }

    private function generateSlugFromName(string $name): string {
        return $this->sanitizeSlug($name);
    }
}
?>