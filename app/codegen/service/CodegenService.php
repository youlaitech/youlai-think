<?php declare(strict_types=1);

namespace app\codegen\service;

use app\common\exception\BusinessException;
use app\common\util\AiService;
use app\common\util\TemplateRenderer;
use app\common\web\ResultCode;
use app\system\service\MenuService;
use think\facade\Db;

/**
 * 代码生成服务
 * 读取数据库表结构，渲染模板生成前后端代码
 */
final class CodegenService
{
    private const TEMPLATE_BASE_DIR = '/templates';

    private const DEFAULT_MODULE_NAME = 'system';
    private const DEFAULT_PACKAGE_NAME = 'app';
    private const DEFAULT_AUTHOR = 'youlai';
    private const DEFAULT_FRONTEND_APP_NAME = 'vue3-element-admin';
    private const DEFAULT_BACKEND_APP_NAME = 'youlai-think';
    private const DEFAULT_REMOVE_TABLE_PREFIX = 'sys_';

    /** 模块名 → 权限前缀，未配置时用模块名 */
    private const PERMISSION_NAMESPACES = ['system' => 'sys'];

    private TemplateRenderer $renderer;

    public function __construct()
    {
        $this->renderer = new TemplateRenderer();
    }

    /**
     * 数据表分页
     */
    public function getTablePage(array $queryParams): array
    {
        $pageNum = (int) ($queryParams['page_num'] ?? $queryParams['pageNum'] ?? 1);
        $pageSize = (int) ($queryParams['page_size'] ?? $queryParams['pageSize'] ?? 10);
        $pageNum = $pageNum > 0 ? $pageNum : 1;
        $pageSize = $pageSize > 0 ? $pageSize : 10;
        $keywords = trim((string) ($queryParams['keywords'] ?? ''));

        // 排除代码生成自身
        $where = "t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME NOT IN ('gen_table','gen_table_column')";
        $bind = [];
        if ($keywords !== '') {
            $where .= ' AND t.TABLE_NAME LIKE ?';
            $bind[] = '%' . $keywords . '%';
        }

        $totalSql = "SELECT COUNT(1) AS total FROM information_schema.TABLES t WHERE {$where}";
        $totalRows = Db::query($totalSql, $bind);
        $total = (int) (($totalRows[0]['total'] ?? 0));

        $offset = ($pageNum - 1) * $pageSize;
        $listSql = "
SELECT
  t.TABLE_NAME AS tableName,
  t.TABLE_COMMENT AS tableComment,
  t.ENGINE AS engine,
  t.TABLE_COLLATION AS tableCollation,
  SUBSTRING_INDEX(t.TABLE_COLLATION, '_', 1) AS charset,
  DATE_FORMAT(t.CREATE_TIME, '%Y-%m-%d %H:%i:%s') AS createTime,
  IF(gt.id IS NULL, 0, 1) AS isConfigured
FROM information_schema.TABLES t
LEFT JOIN gen_table gt
  ON gt.table_name = t.TABLE_NAME AND gt.is_deleted = 0
WHERE {$where}
ORDER BY t.CREATE_TIME DESC
LIMIT ? OFFSET ?
";

        $listRows = Db::query($listSql, array_merge($bind, [$pageSize, $offset]));
        $list = [];
        foreach ($listRows as $r) {
            $list[] = [
                'table_name' => (string) ($r['tableName'] ?? ''),
                'table_comment' => (string) ($r['tableComment'] ?? ''),
                'engine' => (string) ($r['engine'] ?? ''),
                'table_collation' => (string) ($r['tableCollation'] ?? ''),
                'charset' => (string) ($r['charset'] ?? ''),
                'create_time' => (string) ($r['createTime'] ?? ''),
                'is_configured' => isset($r['isConfigured']) ? (int) $r['isConfigured'] : 0,
            ];
        }

        return [$list, $total];
    }

    /**
     * 获取代码生成配置
     */
    public function getGenConfigFormData(string $tableName): array
    {
        $tableName = trim($tableName);
        if ($tableName === '') {
            throw new BusinessException('表名不能为空');
        }

        // 已配置则读取配置表，否则走元数据默认值
        $cfg = Db::name('gen_table')
            ->where('table_name', $tableName)
            ->where('is_deleted', 0)
            ->find();

        if ($cfg) {
            $tableId = (int) ($cfg['id'] ?? 0);
            $fieldRows = [];
            if ($tableId > 0) {
                $fieldRows = Db::name('gen_table_column')
                    ->where('table_id', $tableId)
                    ->order('field_sort', 'asc')
                    ->select()
                    ->toArray();
            }

            $fieldConfigs = [];
            foreach ($fieldRows as $r) {
                $fieldConfigs[] = [
                    'id' => isset($r['id']) ? (string) $r['id'] : null,
                    'column_name' => $r['column_name'] ?? null,
                    'column_type' => $r['column_type'] ?? null,
                    'field_name' => $r['field_name'] ?? null,
                    'field_type' => $r['field_type'] ?? null,
                    'field_comment' => $r['field_comment'] ?? null,
                    'is_show_in_list' => isset($r['is_show_in_list']) ? (int) $r['is_show_in_list'] : 0,
                    'is_show_in_form' => isset($r['is_show_in_form']) ? (int) $r['is_show_in_form'] : 0,
                    'is_show_in_query' => isset($r['is_show_in_query']) ? (int) $r['is_show_in_query'] : 0,
                    'is_required' => isset($r['is_required']) ? (int) $r['is_required'] : 0,
                    'form_type' => isset($r['form_type']) ? (int) $r['form_type'] : null,
                    'query_type' => isset($r['query_type']) ? (int) $r['query_type'] : null,
                    'max_length' => isset($r['max_length']) ? (int) $r['max_length'] : null,
                    'field_sort' => isset($r['field_sort']) ? (int) $r['field_sort'] : null,
                    'dict_type' => $r['dict_type'] ?? null,
                ];
            }

            return [
                'id' => isset($cfg['id']) ? (string) $cfg['id'] : null,
                'table_name' => $cfg['table_name'] ?? $tableName,
                'business_name' => $cfg['business_name'] ?? null,
                'module_name' => $cfg['module_name'] ?? self::DEFAULT_MODULE_NAME,
                'package_name' => $cfg['package_name'] ?? self::DEFAULT_PACKAGE_NAME,
                'entity_name' => $cfg['entity_name'] ?? null,
                'author' => $cfg['author'] ?? self::DEFAULT_AUTHOR,
                'parent_menu_id' => isset($cfg['parent_menu_id']) && $cfg['parent_menu_id'] !== null ? (string) $cfg['parent_menu_id'] : null,
                'backend_app_name' => self::DEFAULT_BACKEND_APP_NAME,
                'frontend_app_name' => self::DEFAULT_FRONTEND_APP_NAME,
                'field_configs' => $fieldConfigs,
                'page_type' => $cfg['page_type'] ?? 'classic',
                'remove_table_prefix' => $cfg['remove_table_prefix'] ?? self::DEFAULT_REMOVE_TABLE_PREFIX,
            ];
        }

        // 表未配置时从 information_schema 读取元信息
        $meta = Db::query(
            "SELECT TABLE_COMMENT AS tableComment FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1",
            [$tableName]
        );
        $tableComment = (string) (($meta[0]['tableComment'] ?? ''));

        $businessName = $tableComment !== '' ? trim(str_replace('表', '', $tableComment)) : $tableName;
        $removePrefix = self::DEFAULT_REMOVE_TABLE_PREFIX;
        $processed = $removePrefix !== '' && str_starts_with($tableName, $removePrefix)
            ? substr($tableName, strlen($removePrefix))
            : $tableName;
        $entityName = $this->toPascalCase($processed);

        // 读取字段元数据生成默认字段配置
        $columns = Db::query(
            "
SELECT
  COLUMN_NAME AS columnName,
  COLUMN_TYPE AS columnType,
  COLUMN_COMMENT AS columnComment,
  IS_NULLABLE AS isNullable,
  CHARACTER_MAXIMUM_LENGTH AS maxLength,
  ORDINAL_POSITION AS ordinalPosition,
  COLUMN_KEY AS columnKey
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
ORDER BY ORDINAL_POSITION ASC
",
            [$tableName]
        );

        $fieldConfigs = [];
        foreach ($columns as $idx => $col) {
            $columnName = (string) ($col['columnName'] ?? '');
            $columnType = (string) ($col['columnType'] ?? '');
            $comment = (string) ($col['columnComment'] ?? '');
            $nullable = strtoupper((string) ($col['isNullable'] ?? 'YES')) === 'YES';
            $maxLength = $col['maxLength'] ?? null;
            $isPk = ((string) ($col['columnKey'] ?? '')) === 'PRI';

            // 根据字段类型推断后端类型与表单类型
            $fieldType = $this->phpTypeByColumnType($columnType);
            $formType = $this->defaultFormTypeByColumnType($columnType, $columnName);

            $isShowInForm = 1;
            $isShowInList = 1;
            $isShowInQuery = 0;

            // 主键不参与查询/表单展示
            if ($isPk) {
                $formType = 10;
                $isShowInQuery = 0;
                $isShowInForm = 0;
            }

            $fieldConfigs[] = [
                'column_name' => $columnName,
                'column_type' => $columnType,
                'field_name' => $this->toCamelCase($columnName),
                'field_type' => $fieldType,
                'field_comment' => $comment,
                'is_required' => $nullable ? 0 : 1,
                'form_type' => $formType,
                'query_type' => 1,
                'max_length' => is_numeric($maxLength) ? (int) $maxLength : null,
                'field_sort' => $idx + 1,
                'is_show_in_list' => $isShowInList,
                'is_show_in_form' => $isShowInForm,
                'is_show_in_query' => $isShowInQuery,
            ];
        }

        return [
            'table_name' => $tableName,
            'business_name' => $businessName,
            'module_name' => self::DEFAULT_MODULE_NAME,
            'package_name' => self::DEFAULT_PACKAGE_NAME,
            'entity_name' => $entityName,
            'author' => self::DEFAULT_AUTHOR,
            'parent_menu_id' => null,
            'backend_app_name' => self::DEFAULT_BACKEND_APP_NAME,
            'frontend_app_name' => self::DEFAULT_FRONTEND_APP_NAME,
            'remove_table_prefix' => $removePrefix,
            'page_type' => 'classic',
            'field_configs' => $fieldConfigs,
        ];
    }

    /**
     * 保存代码生成配置
     */
    public function saveGenConfig(string $tableName, array $formData): bool
    {
        $tableName = trim($tableName);
        if ($tableName === '') {
            throw new BusinessException('表名不能为空');
        }

        $moduleName = trim((string) ($formData['module_name'] ?? ''));
        $moduleName = $moduleName !== '' ? $moduleName : self::DEFAULT_MODULE_NAME;

        $packageName = trim((string) ($formData['package_name'] ?? ''));
        $packageName = $packageName !== '' ? $packageName : self::DEFAULT_PACKAGE_NAME;

        $businessName = trim((string) ($formData['business_name'] ?? ''));
        $businessName = $businessName !== '' ? $businessName : $tableName;

        $entityName = trim((string) ($formData['entity_name'] ?? ''));
        $entityName = $entityName !== '' ? $entityName : $this->toPascalCase($tableName);

        $author = trim((string) ($formData['author'] ?? ''));
        $author = $author !== '' ? $author : self::DEFAULT_AUTHOR;

        $parentMenuId = $formData['parent_menu_id'] ?? null;
        $parentMenuId = $parentMenuId === null || $parentMenuId === '' ? null : (int) $parentMenuId;

        $removeTablePrefix = (string) ($formData['remove_table_prefix'] ?? self::DEFAULT_REMOVE_TABLE_PREFIX);
        $pageType = (string) ($formData['page_type'] ?? 'classic');
        $pageType = $pageType === 'crud' ? 'crud' : 'classic';

        $fieldConfigs = $formData['field_configs'] ?? null;
        if (!is_array($fieldConfigs)) {
            $fieldConfigs = [];
        }

        // 保存主表与字段配置，保证一致性
        Db::transaction(function () use (
            $tableName,
            $moduleName,
            $packageName,
            $businessName,
            $entityName,
            $author,
            $parentMenuId,
            $removeTablePrefix,
            $pageType,
            $fieldConfigs
        ) {
            $now = date('Y-m-d H:i:s');

            $row = Db::name('gen_table')->where('table_name', $tableName)->find();
            if ($row) {
                $tableId = (int) ($row['id'] ?? 0);
                Db::name('gen_table')->where('id', $tableId)->update([
                    'module_name' => $moduleName,
                    'package_name' => $packageName,
                    'business_name' => $businessName,
                    'entity_name' => $entityName,
                    'author' => $author,
                    'parent_menu_id' => $parentMenuId,
                    'remove_table_prefix' => $removeTablePrefix,
                    'page_type' => $pageType,
                    'update_time' => $now,
                    'is_deleted' => 0,
                ]);
            } else {
                $tableId = (int) Db::name('gen_table')->insertGetId([
                    'table_name' => $tableName,
                    'module_name' => $moduleName,
                    'package_name' => $packageName,
                    'business_name' => $businessName,
                    'entity_name' => $entityName,
                    'author' => $author,
                    'parent_menu_id' => $parentMenuId,
                    'remove_table_prefix' => $removeTablePrefix,
                    'page_type' => $pageType,
                    'create_time' => $now,
                    'update_time' => $now,
                    'is_deleted' => 0,
                ]);
            }

            if ($tableId <= 0) {
                throw new BusinessException('生成配置保存失败');
            }

            // 重建字段配置
            Db::name('gen_table_column')->where('table_id', $tableId)->delete();

            $rows = [];
            $sort = 1;
            foreach ($fieldConfigs as $fc) {
                if (!is_array($fc)) {
                    continue;
                }

                $columnName = isset($fc['column_name']) ? trim((string) $fc['column_name']) : '';
                if ($columnName === '') {
                    continue;
                }

                // 未传排序时按输入顺序递增
                $fieldSort = isset($fc['field_sort']) && is_numeric($fc['field_sort']) ? (int) $fc['field_sort'] : $sort;

                $rows[] = [
                    'table_id' => $tableId,
                    'column_name' => $columnName,
                    'column_type' => $fc['column_type'] ?? null,
                    'field_name' => $fc['field_name'] ?? $this->toCamelCase($columnName),
                    'field_type' => $fc['field_type'] ?? null,
                    'field_sort' => $fieldSort,
                    'field_comment' => $fc['field_comment'] ?? null,
                    'max_length' => isset($fc['max_length']) && is_numeric($fc['max_length']) ? (int) $fc['max_length'] : null,
                    'is_required' => isset($fc['is_required']) ? (int) $fc['is_required'] : 0,
                    'is_show_in_list' => isset($fc['is_show_in_list']) ? (int) $fc['is_show_in_list'] : 0,
                    'is_show_in_form' => isset($fc['is_show_in_form']) ? (int) $fc['is_show_in_form'] : 0,
                    'is_show_in_query' => isset($fc['is_show_in_query']) ? (int) $fc['is_show_in_query'] : 0,
                    'query_type' => isset($fc['query_type']) ? (int) $fc['query_type'] : null,
                    'form_type' => isset($fc['form_type']) ? (int) $fc['form_type'] : null,
                    'dict_type' => $fc['dict_type'] ?? null,
                    'create_time' => $now,
                    'update_time' => $now,
                ];
                $sort++;
            }

            if (!empty($rows)) {
                Db::name('gen_table_column')->insertAll($rows);
            }

            //
            if ($parentMenuId !== null && $parentMenuId > 0) {
                try {
                    app()->make(MenuService::class)->addMenuForCodegen(
                        $parentMenuId,
                        $moduleName,
                        $businessName,
                        $entityName
                    );
                } catch (\Throwable $e) {
                    //
                }
            }
        });

        return true;
    }

    /**
     * 用 AI 推断代码生成配置，未推断出的字段沿用原有默认值
     */
    public function aiFillConfig(string $tableName, ?string $requirement = null): array
    {
        $config = $this->getGenConfigFormData($tableName);
        $aiService = new AiService();
        $result = $aiService->chatArray(
            $aiService->loadPrompt('codegen/system.md'),
            $this->buildAiUserPrompt($config, $requirement)
        );

        $businessName = trim((string) ($result['businessName'] ?? ''));
        if ($businessName !== '') {
            $config['business_name'] = $businessName;
        }
        $fieldConfigs = is_array($result['fieldConfigs'] ?? null) ? $result['fieldConfigs'] : [];
        $config['field_configs'] = $this->applyAiFieldConfigs($config['field_configs'] ?? [], $fieldConfigs);

        return $config;
    }

    /**
     * 构造用户提示词，附带表结构与字段清单
     */
    private function buildAiUserPrompt(array $config, ?string $requirement): string
    {
        $columns = [];
        foreach ($config['field_configs'] ?? [] as $field) {
            $columns[] = [
                'columnName' => $field['column_name'] ?? null,
                'columnType' => $field['column_type'] ?? null,
                'fieldComment' => $field['field_comment'] ?? null,
                'isRequired' => $field['is_required'] ?? 0,
            ];
        }

        $requirement = trim((string) $requirement);

        return implode("\n", [
            '表名：' . (string) ($config['table_name'] ?? ''),
            '当前业务名：' . (string) ($config['business_name'] ?? ''),
            '补充说明：' . ($requirement !== '' ? $requirement : '无'),
            '字段列表：',
            (string) json_encode($columns, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * 按列名匹配回填字段配置
     */
    private function applyAiFieldConfigs(array $fieldConfigs, array $aiFields): array
    {
        if ($fieldConfigs === [] || $aiFields === []) {
            return $fieldConfigs;
        }

        $aiFieldMap = [];
        foreach ($aiFields as $field) {
            $columnName = trim((string) ($field['columnName'] ?? ''));
            if ($columnName !== '') {
                $aiFieldMap[$columnName] = $field;
            }
        }

        $intFields = [
            'isRequired' => 'is_required',
            'isShowInList' => 'is_show_in_list',
            'isShowInForm' => 'is_show_in_form',
            'isShowInQuery' => 'is_show_in_query',
        ];

        foreach ($fieldConfigs as $index => $field) {
            $aiField = $aiFieldMap[(string) ($field['column_name'] ?? '')] ?? null;
            if ($aiField === null) {
                continue;
            }

            $comment = trim((string) ($aiField['fieldComment'] ?? ''));
            if ($comment !== '') {
                $fieldConfigs[$index]['field_comment'] = $comment;
            }
            $dictType = trim((string) ($aiField['dictType'] ?? ''));
            if ($dictType !== '') {
                $fieldConfigs[$index]['dict_type'] = $dictType;
            }

            $formType = self::formTypeValue((string) ($aiField['formType'] ?? ''));
            if ($formType !== null) {
                $fieldConfigs[$index]['form_type'] = $formType;
            }
            $queryType = self::queryTypeValue((string) ($aiField['queryType'] ?? ''));
            if ($queryType !== null) {
                $fieldConfigs[$index]['query_type'] = $queryType;
            }

            foreach ($intFields as $aiKey => $fieldKey) {
                if (isset($aiField[$aiKey]) && is_numeric($aiField[$aiKey])) {
                    $fieldConfigs[$index][$fieldKey] = (int) $aiField[$aiKey];
                }
            }
        }

        return $fieldConfigs;
    }

    /**
     * 表单类型枚举名转存储值
     */
    private static function formTypeValue(string $name): ?int
    {
        $values = [
            'INPUT' => 1, 'SELECT' => 2, 'RADIO' => 3, 'CHECK_BOX' => 4, 'INPUT_NUMBER' => 5,
            'SWITCH' => 6, 'TEXT_AREA' => 7, 'DATE' => 8, 'DATE_TIME' => 9, 'HIDDEN' => 10,
        ];

        return $values[strtoupper(trim($name))] ?? null;
    }

    /**
     * 查询类型枚举名转存储值
     */
    private static function queryTypeValue(string $name): ?int
    {
        $values = [
            'EQ' => 1, 'LIKE' => 2, 'IN' => 3, 'BETWEEN' => 4, 'GT' => 5,
            'GE' => 6, 'LT' => 7, 'LE' => 8, 'NE' => 9, 'LIKE_LEFT' => 10,
        ];

        return $values[strtoupper(trim($name))] ?? null;
    }

    /**
     * 删除代码生成配置
     */
    public function deleteGenConfig(string $tableName): bool
    {
        $tableName = trim($tableName);
        if ($tableName === '') {
            throw new BusinessException('表名不能为空');
        }

        $row = Db::name('gen_table')->where('table_name', $tableName)->where('is_deleted', 0)->find();
        if (!$row) {
            return true;
        }

        $tableId = (int) ($row['id'] ?? 0);

        // 标记删除并清理字段配置
        Db::transaction(function () use ($tableId) {
            $now = date('Y-m-d H:i:s');
            Db::name('gen_table')->where('id', $tableId)->update([
                'is_deleted' => 1,
                'update_time' => $now,
            ]);
            Db::name('gen_table_column')->where('table_id', $tableId)->delete();
        });

        return true;
    }

    /**
     * 代码预览
     */
    public function getCodegenPreviewData(string $tableName, string $pageType = 'classic', string $type = 'ts'): array
    {
        $config = $this->getGenConfigFormData($tableName);
        $finalPageType = (string) ($config['page_type'] ?? 'classic');
        if ($finalPageType === '') {
            $finalPageType = $pageType;
        }
        $finalPageType = $finalPageType === 'crud' ? 'crud' : 'classic';
        $frontendType = strtolower(trim($type)) === 'js' ? 'js' : 'ts';

        $entityName = (string) ($config['entity_name'] ?? $this->toPascalCase($tableName));
        $moduleName = (string) ($config['module_name'] ?? self::DEFAULT_MODULE_NAME);
        $businessName = (string) ($config['business_name'] ?? $tableName);
        $entityKebab = $this->toKebabCase($entityName);
        $moduleNameStudly = $this->toPascalCase($moduleName);

        $fieldConfigs = $config['field_configs'] ?? [];
        if (!is_array($fieldConfigs)) {
            $fieldConfigs = [];
        }

        $previews = [];

        $tableNameFinal = (string) ($config['table_name'] ?? $tableName);
        $fieldSql = $this->buildFieldSql($fieldConfigs);
        $fieldsTs = $this->buildFieldsTs($fieldConfigs);
        $listFieldsTs = $this->buildListFieldsTs($fieldConfigs);
        $formFieldsTs = $this->buildFormFieldsTs($fieldConfigs);
        $queryFieldsTs = $this->buildQueryFieldsTs($fieldConfigs);
        $searchFormItems = $this->buildSearchFormItems($fieldConfigs);
        $tableColumns = $this->buildTableColumns($fieldConfigs);
        $formItems = $this->buildFormItems($fieldConfigs);
        $rules = $this->buildFormRules($fieldConfigs);
        $searchSlotsCurd = $this->buildCurdSearchSlots($fieldConfigs);
        $listSlotsCurd = $this->buildCurdListSlots($fieldConfigs);
        $formSlotsCurd = $this->buildCurdFormSlots($fieldConfigs);
        $searchConfigItemsCurd = $this->buildCurdSearchConfigItems($fieldConfigs);
        $contentColsCurd = $this->buildCurdContentCols($fieldConfigs);
        $modalFormItemsCurd = $this->buildCurdModalFormItems($fieldConfigs);
        $vars = [
            'tableName' => $tableNameFinal,
            'entityName' => $entityName,
            'entityKebab' => $entityKebab,
            'entityKebabPlural' => $this->pluralize($entityKebab),
            'permPrefix' => $this->resolvePermPrefix($moduleName) . ':' . $entityKebab,
            'businessName' => $businessName,
            'moduleName' => $moduleName,
            'moduleNameStudly' => $moduleNameStudly,
            'pageType' => $finalPageType,
            'fieldSql' => $fieldSql,
            'fieldsTs' => $fieldsTs,
            'listFieldsTs' => $listFieldsTs,
            'formFieldsTs' => $formFieldsTs,
            'queryFieldsTs' => $queryFieldsTs,
            'searchFormItems' => $searchFormItems,
            'tableColumns' => $tableColumns,
            'formItems' => $formItems,
            'rules' => $rules,
            'searchSlotsCurd' => $searchSlotsCurd,
            'listSlotsCurd' => $listSlotsCurd,
            'formSlotsCurd' => $formSlotsCurd,
            'searchConfigItemsCurd' => $searchConfigItemsCurd,
            'contentColsCurd' => $contentColsCurd,
            'modalFormItemsCurd' => $modalFormItemsCurd,
            'softDeleteWhere' => $this->buildSoftDeleteWhere($fieldConfigs),
            'createDataMerge' => $this->buildCreateDataMerge($fieldConfigs),
            'updateDataMerge' => $this->buildUpdateDataMerge($fieldConfigs),
            'deleteBody' => $this->buildDeleteBody($fieldConfigs, $tableNameFinal),
        ];

        $previews[] = $this->buildPreviewItem(
            self::DEFAULT_BACKEND_APP_NAME . '/app/' . $moduleName . '/model',
            $entityName . '.php',
            $this->renderFromTemplate('backend/model.php.tpl', $vars),
            'backend'
        );

        $previews[] = $this->buildPreviewItem(
            self::DEFAULT_BACKEND_APP_NAME . '/app/' . $moduleName . '/service',
            $entityName . 'Service.php',
            $this->renderFromTemplate('backend/service.php.tpl', $vars),
            'backend'
        );

        $previews[] = $this->buildPreviewItem(
            self::DEFAULT_BACKEND_APP_NAME . '/app/' . $moduleName . '/controller',
            $entityName . 'Controller.php',
            $this->renderFromTemplate('backend/controller.php.tpl', $vars),
            'backend'
        );

        $previews[] = $this->buildPreviewItem(
            self::DEFAULT_BACKEND_APP_NAME . '/route',
            $entityKebab . '.php',
            $this->renderFromTemplate('backend/route.php.tpl', $vars),
            'backend'
        );

        $apiTpl = $this->resolveFrontendTemplatePath('frontend/api.ts.tpl', $frontendType);
        $apiExt = $this->resolveFrontendExtension('api', $frontendType);
        $previews[] = $this->buildPreviewItem(
            self::DEFAULT_FRONTEND_APP_NAME . '/src/api/' . $moduleName . '/' . $entityKebab,
            'index' . $apiExt,
            $this->renderFromTemplate($apiTpl, $vars),
            'frontend'
        );

        if ($frontendType !== 'js') {
            $previews[] = $this->buildPreviewItem(
                self::DEFAULT_FRONTEND_APP_NAME . '/src/api/' . $moduleName . '/' . $entityKebab,
                'types.ts',
                $this->renderFromTemplate('frontend/ts/types.ts.tpl', $vars),
                'frontend'
            );
        }

        $viewTpl = $this->resolveFrontendTemplatePath('frontend/index.vue.tpl', $frontendType);
        if ($finalPageType === 'crud') {
            if ($viewTpl === 'frontend/js/index.vue.tpl') {
                $viewTpl = 'frontend/js/index.crud.vue.tpl';
            } elseif ($viewTpl === 'frontend/ts/index.vue.tpl') {
                $viewTpl = 'frontend/ts/index.crud.vue.tpl';
            }
        }
        $previews[] = $this->buildPreviewItem(
            self::DEFAULT_FRONTEND_APP_NAME . '/src/views/' . $moduleName . '/' . $entityKebab,
            'index.vue',
            $this->renderFromTemplate($viewTpl, $vars),
            'frontend'
        );

        return $previews;
    }

    /**
     * 下载代码 zip
     */
    public function downloadZip(array $tableNames, string $pageType = 'classic', string $type = 'ts'): array
    {
        $tableNames = array_values(array_filter(array_map('trim', $tableNames), fn($v) => $v !== ''));
        if (empty($tableNames)) {
            throw new BusinessException('表名不能为空');
        }

        if (!class_exists('ZipArchive')) {
            throw new BusinessException('ZipArchive 扩展未启用');
        }

        $zipPath = (string) tempnam(sys_get_temp_dir(), 'codegen_');
        $zip = new \ZipArchive();
        $opened = $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($opened !== true) {
            throw new BusinessException('创建 zip 失败');
        }

        foreach ($tableNames as $tableName) {
            $list = $this->getCodegenPreviewData($tableName, $pageType, $type);
            foreach ($list as $item) {
                $path = (string) ($item['path'] ?? '');
                $fileName = (string) ($item['file_name'] ?? '');
                $content = (string) ($item['content'] ?? '');
                if ($path === '' || $fileName === '') {
                    continue;
                }

                $entryName = str_replace('\\', '/', rtrim($path, '/\\') . '/' . $fileName);
                $zip->addFromString($entryName, $content);
            }
        }

        $zip->close();
        $bin = (string) file_get_contents($zipPath);
        @unlink($zipPath);

        return [
            'file_name' => self::DEFAULT_BACKEND_APP_NAME . '-code.zip',
            'bin' => $bin,
        ];
    }

    private function renderFromTemplate(string $relativePath, array $vars): string
    {
        $base = dirname(__DIR__) . self::TEMPLATE_BASE_DIR;
        $file = $base . '/' . ltrim($relativePath, '/');
        if (!is_file($file)) {
            throw new BusinessException('模板不存在 ' . $relativePath);
        }

        $tpl = (string) file_get_contents($file);
        return $this->renderer->render($tpl, $vars);
    }

    private function resolveFrontendTemplatePath(string $relativePath, string $frontendType): string
    {
        if ($frontendType === 'js') {
            if ($relativePath === 'frontend/api.ts.tpl') {
                return 'frontend/js/api.js.tpl';
            }
            if ($relativePath === 'frontend/index.vue.tpl') {
                return 'frontend/js/index.vue.tpl';
            }
            return $relativePath;
        }

        if (str_starts_with($relativePath, 'frontend/')) {
            return str_replace('frontend/', 'frontend/ts/', $relativePath);
        }
        return $relativePath;
    }

    private function resolveFrontendExtension(string $templateName, string $frontendType): string
    {
        if ($frontendType !== 'js') {
            return '.ts';
        }
        if ($templateName === 'api') {
            return '.js';
        }
        return '.ts';
    }

    private function buildPreviewItem(string $path, string $fileName, string $content, string $scope): array
    {
        return [
            'path' => $path,
            'file_name' => $fileName,
            'content' => $content,
            'scope' => $scope,
            'language' => $this->resolveLanguage($fileName),
        ];
    }

    private function resolveLanguage(string $fileName): string
    {
        return strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));
    }

    private function buildFieldSql(array $fieldConfigs): string
    {
        $selectFields = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc)) {
                continue;
            }
            if (($fc['is_show_in_list'] ?? 0) != 1) {
                continue;
            }
            $col = trim((string) ($fc['column_name'] ?? ''));
            if ($col !== '' && !in_array($col, $selectFields, true)) {
                $selectFields[] = $col;
            }
        }
        return !empty($selectFields) ? implode(',', $selectFields) : '*';
    }

    private function buildSoftDeleteWhere(array $fieldConfigs): string
    {
        return $this->hasColumn($fieldConfigs, 'is_deleted') ? "->where('is_deleted', 0)" : '';
    }

    private function buildCreateDataMerge(array $fieldConfigs): string
    {
        $hasCreate = $this->hasColumn($fieldConfigs, 'create_time');
        $hasUpdate = $this->hasColumn($fieldConfigs, 'update_time');
        $hasDeleted = $this->hasColumn($fieldConfigs, 'is_deleted');
        if (!$hasCreate && !$hasUpdate && !$hasDeleted) {
            return '';
        }

        $lines = ["        \$now = date('Y-m-d H:i:s');"];
        if ($hasCreate) {
            $lines[] = "        \$data['create_time'] = \$now;";
        }
        if ($hasUpdate) {
            $lines[] = "        \$data['update_time'] = \$now;";
        }
        if ($hasDeleted) {
            $lines[] = "        \$data['is_deleted'] = 0;";
        }
        return implode("\n", $lines) . "\n";
    }

    private function buildUpdateDataMerge(array $fieldConfigs): string
    {
        if (!$this->hasColumn($fieldConfigs, 'update_time')) {
            return '';
        }

        return "        \$data['update_time'] = date('Y-m-d H:i:s');\n";
    }

    private function buildDeleteBody(array $fieldConfigs, string $tableName): string
    {
        if (!$this->hasColumn($fieldConfigs, 'is_deleted')) {
            return "        Db::name('{$tableName}')->whereIn('id', \$idList)->delete();";
        }

        $payload = "        \$payload = ['is_deleted' => 1";
        if ($this->hasColumn($fieldConfigs, 'update_time')) {
            $payload .= ", 'update_time' => date('Y-m-d H:i:s')";
        }
        $payload .= "];\n";
        $payload .= "        Db::name('{$tableName}')->whereIn('id', \$idList)->update(\$payload);";
        return $payload;
    }

    private function hasColumn(array $fieldConfigs, string $columnName): bool
    {
        $target = strtolower($columnName);
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc)) {
                continue;
            }
            $name = strtolower((string) ($fc['column_name'] ?? ''));
            if ($name === $target) {
                return true;
            }
        }
        return false;
    }

    private function buildFieldsTs(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc)) {
                continue;
            }
            $name = trim((string) ($fc['field_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $comment = trim((string) ($fc['field_comment'] ?? ''));
            $comment = $comment !== '' ? $comment : $name;
            $type = (string) ($fc['field_type'] ?? 'string');
            $tsType = $this->tsTypeByPhpType($type);
            $lines[] = "  /** {$comment} */";
            $lines[] = "  {$name}?: {$tsType};";
        }

        return !empty($lines) ? implode("\n", $lines) : '  id?: string;';
    }

    private function buildListFieldsTs(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_list'] ?? 0) != 1) {
                continue;
            }
            $name = trim((string) ($fc['field_name'] ?? ''));
            if ($name === '' || $name === 'id') {
                continue;
            }
            $comment = trim((string) ($fc['field_comment'] ?? ''));
            $comment = $comment !== '' ? $comment : $name;
            $type = (string) ($fc['field_type'] ?? 'string');
            $tsType = $this->tsTypeByPhpType($type);
            $lines[] = "  /** {$comment} */";
            $lines[] = "  {$name}?: {$tsType};";
        }

        return !empty($lines) ? implode("\n", $lines) : '  id?: string;';
    }

    private function buildFormFieldsTs(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_form'] ?? 0) != 1) {
                continue;
            }
            $name = trim((string) ($fc['field_name'] ?? ''));
            if ($name === '' || $name === 'id') {
                continue;
            }
            $comment = trim((string) ($fc['field_comment'] ?? ''));
            $comment = $comment !== '' ? $comment : $name;
            $type = (string) ($fc['field_type'] ?? 'string');
            $tsType = $this->tsTypeByPhpType($type);
            $lines[] = "  /** {$comment} */";
            $lines[] = "  {$name}?: {$tsType};";
        }

        return !empty($lines) ? implode("\n", $lines) : '  id?: string;';
    }

    private function buildQueryFieldsTs(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_query'] ?? 0) != 1) {
                continue;
            }
            $name = trim((string) ($fc['field_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $comment = trim((string) ($fc['field_comment'] ?? ''));
            $comment = $comment !== '' ? $comment : $name;
            $type = (string) ($fc['field_type'] ?? 'string');
            $tsType = $this->tsTypeByPhpType($type);
            $queryType = (int) ($fc['query_type'] ?? 0);
            $formType = (int) ($fc['form_type'] ?? 0);
            $lines[] = "  /** {$comment} */";
            if ($this->isDateFormType($formType) && $queryType === 4) {
                $lines[] = "  {$name}?: [string, string];";
            } elseif ($queryType === 3) {
                $lines[] = "  {$name}?: string[];";
            } elseif ($queryType === 4) {
                $lines[] = "  {$name}: [{$tsType} | null, {$tsType} | null];";
            } else {
                $lines[] = "  {$name}?: {$tsType};";
            }
        }

        return !empty($lines) ? implode("\n", $lines) : '  keywords?: string;';
    }

    private function buildSearchFormItems(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_query'] ?? 0) != 1) {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : (string) ($fc['field_name'] ?? '');
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $formType = (int) ($fc['form_type'] ?? 1);
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            $queryType = (int) ($fc['query_type'] ?? 0);

            $lines[] = "        <el-form-item label=\"{$label}\" prop=\"{$fieldName}\">";
            if ($dictType !== '') {
                $lines[] = "          <DictSelect v-model=\"params.{$fieldName}\" code=\"{$dictType}\" />";
            } elseif ($this->isDateFormType($formType)) {
                if ($queryType === 4) {
                    $lines[] = "          <el-date-picker";
                    $lines[] = "            class=\"w-field-lg\"";
                    $lines[] = "            v-model=\"params.{$fieldName}\"";
                    $lines[] = "            type=\"daterange\"";
                    $lines[] = "            range-separator=\"~\"";
                    $lines[] = "            start-placeholder=\"开始时间\"";
                    $lines[] = "            end-placeholder=\"结束时间\"";
                    $lines[] = "            value-format=\"YYYY-MM-DD\"";
                    $lines[] = "          />";
                } else {
                    $type = $formType === 9 ? 'datetime' : 'date';
                    $format = $formType === 9 ? 'YYYY-MM-DD HH:mm:ss' : 'YYYY-MM-DD';
                    $lines[] = "          <el-date-picker";
                    $lines[] = "            class=\"w-field-lg\"";
                    $lines[] = "            v-model=\"params.{$fieldName}\"";
                    $lines[] = "            type=\"{$type}\"";
                    $lines[] = "            placeholder=\"{$label}\"";
                    $lines[] = "            value-format=\"{$format}\"";
                    $lines[] = "          />";
                }
            } elseif ($formType === 5) {
                $lines[] = "          <el-input-number v-model=\"params.{$fieldName}\" placeholder=\"{$label}\" />";
            } elseif ($formType === 6) {
                $lines[] = "          <el-switch v-model=\"params.{$fieldName}\" :active-value=\"1\" :inactive-value=\"0\" />";
            } else {
                if ($formType === 2) {
                    $lines[] = "          <el-select v-model=\"params.{$fieldName}\" class=\"w-field-md\" placeholder=\"请选择{$label}\">";
                    $lines[] = "            <el-option :value=\"1\" label=\"选项一\" />";
                    $lines[] = "            <el-option :value=\"2\" label=\"选项二\" />";
                    $lines[] = "          </el-select>";
                } else {
                    $lines[] = "          <el-input v-model=\"params.{$fieldName}\" placeholder=\"{$label}\" clearable />";
                }
            }
            $lines[] = "        </el-form-item>";
        }

        return implode("\n", $lines);
    }

    private function buildTableColumns(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_list'] ?? 0) != 1) {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : (string) ($fc['field_name'] ?? '');
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            if ($dictType !== '') {
                $lines[] = "        <el-table-column label=\"{$label}\" width=\"150\" align=\"center\">";
                $lines[] = "          <template #default=\"scope\">";
                $lines[] = "            <DictTag v-model=\"scope.row.{$fieldName}\" code=\"{$dictType}\" />";
                $lines[] = "          </template>";
                $lines[] = "        </el-table-column>";
            } else {
                $lines[] = "        <el-table-column";
                $lines[] = "          key=\"{$fieldName}\"";
                $lines[] = "          label=\"{$label}\"";
                $lines[] = "          prop=\"{$fieldName}\"";
                $lines[] = "          min-width=\"150\"";
                $lines[] = "          align=\"center\"";
                $lines[] = "        />";
            }
        }

        return implode("\n", $lines);
    }

    private function buildFormItems(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc)) {
                continue;
            }
            $formType = (int) ($fc['form_type'] ?? 1);
            if (($fc['is_show_in_form'] ?? 0) != 1 || $formType === 10) {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : (string) ($fc['field_name'] ?? '');
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));

            $lines[] = "        <el-form-item label=\"{$label}\" prop=\"{$fieldName}\">";
            if ($dictType !== '') {
                $type = 'select';
                if ($formType === 3) {
                    $type = 'radio';
                } elseif ($formType === 4) {
                    $type = 'checkbox';
                }
                $lines[] = "          <DictSelect v-model=\"formData.{$fieldName}\" code=\"{$dictType}\" type=\"{$type}\" />";
            } elseif ($this->isDateFormType($formType)) {
                $type = $formType === 9 ? 'datetime' : 'date';
                $format = $formType === 9 ? 'YYYY-MM-DD HH:mm:ss' : 'YYYY-MM-DD';
                $lines[] = "          <el-date-picker";
                $lines[] = "            class=\"w-field-lg\"";
                $lines[] = "            v-model=\"formData.{$fieldName}\"";
                $lines[] = "            type=\"{$type}\"";
                $lines[] = "            placeholder=\"{$label}\"";
                $lines[] = "            value-format=\"{$format}\"";
                $lines[] = "          />";
            } elseif ($formType === 5) {
                $lines[] = "          <el-input-number v-model=\"formData.{$fieldName}\" placeholder=\"{$label}\" />";
            } elseif ($formType === 6) {
                $lines[] = "          <el-switch v-model=\"formData.{$fieldName}\" :active-value=\"1\" :inactive-value=\"0\" />";
            } elseif ($formType === 7) {
                $lines[] = "          <el-input type=\"textarea\" v-model=\"formData.{$fieldName}\" placeholder=\"{$label}\" />";
            } else {
                $lines[] = "          <el-input v-model=\"formData.{$fieldName}\" placeholder=\"{$label}\" />";
            }
            $lines[] = "        </el-form-item>";
        }

        return implode("\n", $lines);
    }

    private function buildFormRules(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_form'] ?? 0) != 1 || ($fc['is_required'] ?? 0) != 1) {
                continue;
            }
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : $fieldName;
            $lines[] = "  {$fieldName}: [{ required: true, message: \"请输入{$label}\", trigger: \"blur\" }],";
        }

        return !empty($lines) ? implode("\n", $lines) : '';
    }

    private function buildCurdSearchSlots(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_query'] ?? 0) != 1) {
                continue;
            }
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            $formType = (int) ($fc['form_type'] ?? 0);
            $queryType = (int) ($fc['query_type'] ?? 0);
            if ($queryType === 3) {
                if ($dictType !== '') {
                    $lines[] = "      <template #search-{$fieldName}=\"{ formData, prop, attrs }\">";
                    $lines[] = "        <DictSelect v-model=\"formData[prop]\" type=\"checkbox\" code=\"{$dictType}\" v-bind=\"attrs\" />";
                    $lines[] = "      </template>";
                }
                continue;
            }
            if ($queryType === 4 && !$this->isDateFormType($formType)) {
                $tsType = $this->tsTypeByPhpType((string) ($fc['field_type'] ?? 'string'));
                $lines[] = "      <template #search-{$fieldName}=\"{ formData, prop, attrs }\">";
                $lines[] = "        <div class=\"flex w-full items-center gap-2\" v-bind=\"attrs\">";
                if ($tsType === 'number') {
                    $lines[] = "          <el-input-number v-model=\"formData[prop][0]\" placeholder=\"最小值\" class=\"flex-1\" />";
                    $lines[] = "          <span class=\"text-[var(--el-text-color-placeholder)]\">~</span>";
                    $lines[] = "          <el-input-number v-model=\"formData[prop][1]\" placeholder=\"最大值\" class=\"flex-1\" />";
                } else {
                    $lines[] = "          <el-input v-model=\"formData[prop][0]\" placeholder=\"开始值\" clearable class=\"flex-1\" />";
                    $lines[] = "          <span class=\"text-[var(--el-text-color-placeholder)]\">~</span>";
                    $lines[] = "          <el-input v-model=\"formData[prop][1]\" placeholder=\"结束值\" clearable class=\"flex-1\" />";
                }
                $lines[] = "        </div>";
                $lines[] = "      </template>";
                continue;
            }
            if ($dictType !== '') {
                $type = $this->dictSelectType($formType);
                $lines[] = "      <template #search-{$fieldName}=\"{ formData, prop, attrs }\">";
                $lines[] = "        <DictSelect v-model=\"formData[prop]\" code=\"{$dictType}\" type=\"{$type}\" v-bind=\"attrs\" />";
                $lines[] = "      </template>";
            }
        }

        return implode("\n", $lines);
    }

    private function buildCurdListSlots(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_list'] ?? 0) != 1) {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($dictType === '' || $fieldName === '') {
                continue;
            }
            $lines[] = "      <template #table-cell-{$fieldName}=\"{ row }\">";
            $lines[] = "        <DictTag :model-value=\"row.{$fieldName}\" code=\"{$dictType}\" />";
            $lines[] = "      </template>";
        }

        return implode("\n", $lines);
    }

    private function buildCurdFormSlots(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_form'] ?? 0) != 1 || (int) ($fc['form_type'] ?? 0) === 10) {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($dictType === '' || $fieldName === '') {
                continue;
            }
            $type = $this->dictSelectType((int) ($fc['form_type'] ?? 0));
            $lines[] = "      <template #form-{$fieldName}=\"{ formData, prop, attrs }\">";
            $lines[] = "        <DictSelect v-model=\"formData[prop]\" code=\"{$dictType}\" type=\"{$type}\" v-bind=\"attrs\" />";
            $lines[] = "      </template>";
        }

        return implode("\n", $lines);
    }

    private function buildCurdSearchConfigItems(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_query'] ?? 0) != 1) {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : (string) ($fc['field_name'] ?? '');
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            $formType = (int) ($fc['form_type'] ?? 1);
            $queryType = (int) ($fc['query_type'] ?? 0);

            $lines[] = "    {";
            $lines[] = "      prop: \"{$fieldName}\",";
            $lines[] = "      label: \"{$label}\",";
            if ($queryType === 3) {
                if ($dictType !== '') {
                    $lines[] = "      type: \"custom\",";
                    $lines[] = "      initialValue: [],";
                    $lines[] = "      attrs: { clearable: true },";
                } else {
                    $lines[] = "      type: \"input-tag\",";
                    $lines[] = "      attrs: { clearable: true },";
                }
            } elseif ($queryType === 4) {
                if ($this->isDateFormType($formType)) {
                    $lines[] = "      type: \"date-picker\",";
                    $lines[] = "      initialValue: [],";
                    $lines[] = "      attrs: {";
                    $lines[] = $formType === 9
                        ? "        type: \"datetimerange\","
                        : "        type: \"daterange\",";
                    $lines[] = $formType === 9
                        ? "        valueFormat: \"YYYY-MM-DD HH:mm:ss\","
                        : "        valueFormat: \"YYYY-MM-DD\",";
                    $lines[] = $formType === 9
                        ? "        startPlaceholder: \"开始时间\","
                        : "        startPlaceholder: \"开始日期\",";
                    $lines[] = $formType === 9
                        ? "        endPlaceholder: \"结束时间\","
                        : "        endPlaceholder: \"结束日期\",";
                    $lines[] = "      },";
                } else {
                    $lines[] = "      type: \"custom\",";
                    $lines[] = "      initialValue: [null, null],";
                }
            } elseif ($dictType !== '') {
                $lines[] = "      type: \"custom\",";
                $lines[] = "      attrs: { clearable: true },";
            } elseif ($this->isDateFormType($formType)) {
                $lines[] = "      type: \"date-picker\",";
                $lines[] = $formType === 9
                    ? "      attrs: { type: \"datetime\", valueFormat: \"YYYY-MM-DD HH:mm:ss\", clearable: true },"
                    : "      attrs: { type: \"date\", valueFormat: \"YYYY-MM-DD\", clearable: true },";
            } elseif ($formType === 5) {
                $lines[] = "      type: \"input-number\",";
                $lines[] = "      attrs: { clearable: true },";
            } else {
                $lines[] = "      type: \"input\",";
                $lines[] = "      attrs: { clearable: true },";
            }
            $lines[] = "    },";
        }

        return implode("\n", $lines);
    }

    private function buildCurdContentCols(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_list'] ?? 0) != 1) {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : (string) ($fc['field_name'] ?? '');
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $lines[] = "    { prop: \"{$fieldName}\", label: \"{$label}\", minWidth: 120 },";
        }

        return implode("\n", $lines);
    }

    private function buildCurdModalFormItems(array $fieldConfigs): string
    {
        $lines = [];
        foreach ($fieldConfigs as $fc) {
            if (!is_array($fc) || ($fc['is_show_in_form'] ?? 0) != 1 || (int) ($fc['form_type'] ?? 0) === 10) {
                continue;
            }
            $label = trim((string) ($fc['field_comment'] ?? ''));
            $label = $label !== '' ? $label : (string) ($fc['field_name'] ?? '');
            $fieldName = (string) ($fc['field_name'] ?? '');
            if ($fieldName === '') {
                continue;
            }
            $dictType = trim((string) ($fc['dict_type'] ?? ''));
            $formType = (int) ($fc['form_type'] ?? 1);
            $required = ((int) ($fc['is_required'] ?? 0)) === 1;

            $lines[] = "    {";
            $lines[] = "      prop: \"{$fieldName}\",";
            $lines[] = "      label: \"{$label}\",";
            if ($required) {
                $lines[] = "      required: true,";
            }
            if ($dictType !== '') {
                $lines[] = "      type: \"custom\",";
            } elseif ($formType === 2) {
                $lines[] = "      type: \"select\",";
                $lines[] = "      options: [],";
            } elseif ($formType === 3) {
                $lines[] = "      type: \"radio\",";
                $lines[] = "      options: [],";
            } elseif ($formType === 4) {
                $lines[] = "      type: \"checkbox\",";
                $lines[] = "      initialValue: [],";
                $lines[] = "      options: [],";
            } elseif ($formType === 5) {
                $lines[] = "      type: \"input-number\",";
            } elseif ($formType === 6) {
                $lines[] = "      type: \"switch\",";
                $lines[] = "      initialValue: 1,";
                $lines[] = "      attrs: { activeValue: 1, inactiveValue: 0 },";
            } elseif ($this->isDateFormType($formType)) {
                $lines[] = "      type: \"date-picker\",";
                $lines[] = ($formType === 9)
                    ? "      attrs: { type: \"datetime\", valueFormat: \"YYYY-MM-DD HH:mm:ss\" },"
                    : "      attrs: { type: \"date\", valueFormat: \"YYYY-MM-DD\" },";
            } elseif ($formType === 7) {
                $lines[] = "      type: \"input\",";
                $lines[] = "      attrs: { type: \"textarea\", rows: 3 },";
            } else {
                $lines[] = "      type: \"input\",";
                if (stripos($fieldName, 'password') !== false || stripos($fieldName, 'pwd') !== false) {
                    $lines[] = "      attrs: { type: \"password\", showPassword: true },";
                }
            }
            $lines[] = "    },";
        }

        return implode("\n", $lines);
    }

    private function dictSelectType(int $formType): string
    {
        if ($formType === 3) {
            return 'radio';
        }
        if ($formType === 4) {
            return 'checkbox';
        }
        return 'select';
    }

    private function crudSearchType(int $formType): string
    {
        if ($formType === 5) {
            return 'input-number';
        }
        if ($this->isDateFormType($formType)) {
            return 'date-picker';
        }
        return 'input';
    }

    private function crudFormType(int $formType): string
    {
        if ($formType === 2) {
            return 'select';
        }
        if ($formType === 3) {
            return 'radio';
        }
        if ($formType === 4) {
            return 'checkbox';
        }
        if ($formType === 5) {
            return 'input-number';
        }
        if ($formType === 6) {
            return 'switch';
        }
        if ($formType === 7) {
            return 'input';
        }
        if ($this->isDateFormType($formType)) {
            return 'date-picker';
        }
        return 'input';
    }

    private function isDateFormType(int $formType): bool
    {
        return $formType === 8 || $formType === 9;
    }

    private function tsTypeByPhpType(string $phpType): string
    {
        $t = strtolower(trim($phpType));
        if ($t === 'int' || $t === 'float') {
            return 'number';
        }
        if ($t === 'bool' || $t === 'boolean') {
            return 'boolean';
        }
        return 'string';
    }

    private function phpTypeByColumnType(string $columnType): string
    {
        $t = $this->normalizeColumnType($columnType);
        if ($t === 'boolean' || $t === 'bit') {
            return 'bool';
        }
        if (str_contains($t, 'int')) {
            return 'int';
        }
        if (str_contains($t, 'decimal') || str_contains($t, 'numeric') || str_contains($t, 'float') || str_contains($t, 'double')) {
            return 'float';
        }
        return 'string';
    }

    private function defaultFormTypeByColumnType(string $columnType, string $columnName): int
    {
        $t = $this->normalizeColumnType($columnType);
        $name = strtolower($columnName);

        if ($t === 'date') {
            return 8;
        }
        if (in_array($t, ['datetime', 'timestamp'], true)) {
            return 9;
        }
        if (str_contains($t, 'text') || str_contains($t, 'json')) {
            return 7;
        }
        if (str_contains($t, 'decimal') || str_contains($t, 'numeric') || str_contains($t, 'float') || str_contains($t, 'double')) {
            return 5;
        }
        if (str_contains($t, 'int') || str_contains($t, 'bigint') || str_contains($t, 'smallint') || str_contains($t, 'mediumint')) {
            if (str_contains($t, 'tinyint') && (str_starts_with($name, 'is_') || str_starts_with($name, 'has_'))) {
                return 6;
            }
            return 5;
        }

        return 1;
    }

    private function normalizeColumnType(string $columnType): string
    {
        $t = strtolower(trim($columnType));
        $t = str_replace(['unsigned', 'zerofill'], '', $t);
        $t = trim($t);
        if (str_contains($t, '(')) {
            $t = trim(explode('(', $t, 2)[0]);
        }
        return $t;
    }

    private function lowerFirst(string $s): string
    {
        if ($s === '') {
            return $s;
        }
        return strtolower($s[0]) . substr($s, 1);
    }

    /** 模块名 → 权限前缀命名空间，未配置时用模块名 */
    private function resolvePermPrefix(string $moduleName): string
    {
        return self::PERMISSION_NAMESPACES[$moduleName] ?? $moduleName;
    }

    /** 英文复数化：y→ies、s/x/z/ch/sh→es、其余 +s */
    private function pluralize(string $word): string
    {
        if (preg_match('/(s|x|z|ch|sh)$/', $word)) {
            return $word . 'es';
        }
        if (preg_match('/[^aeiou]y$/', $word)) {
            return substr($word, 0, -1) . 'ies';
        }
        return $word . 's';
    }

    private function toKebabCase(string $s): string
    {
        $out = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            $isUpper = $ch >= 'A' && $ch <= 'Z';
            if ($i > 0 && $isUpper) {
                $out .= '-';
            }
            $out .= $ch;
        }
        $out = str_replace('_', '-', $out);
        return strtolower($out);
    }

    private function toCamelCase(string $s): string
    {
        $s = strtolower(trim($s));
        $parts = preg_split('/[_-]+/', $s) ?: [];
        $parts = array_values(array_filter($parts, fn($v) => $v !== ''));
        if (empty($parts)) {
            return '';
        }

        $first = array_shift($parts);
        $rest = array_map(fn($p) => strtoupper($p[0]) . substr($p, 1), $parts);
        return $first . implode('', $rest);
    }

    private function toPascalCase(string $s): string
    {
        $camel = $this->toCamelCase($s);
        if ($camel === '') {
            return '';
        }
        return strtoupper($camel[0]) . substr($camel, 1);
    }
}
