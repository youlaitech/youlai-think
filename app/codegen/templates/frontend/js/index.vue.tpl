<template>
  <div class="page-container">
    <SearchForm ref="searchFormRef" :model="params" @search="handleQuery" @reset="handleResetQuery">
{$searchFormItems}
        <el-form-item>
          <el-button type="primary" @click="handleQuery">搜索</el-button>
          <el-button @click="handleResetQuery">重置</el-button>
        </el-form-item>
    </SearchForm>

    <el-card ref="tableWrapperRef" class="page-content page-content--flush" shadow="never">
      <TableToolbar
        :loading="loading"
        @refresh="fetchData"
        @toggle-fullscreen="toggleFullscreen"
      >
        <el-button
          v-if="hasSelection"
          v-hasPerm="['{$permPrefix}:delete']"
          type="danger"
          plain
          @click="handleBatchDelete()"
        >
          批量删除 ({{ selectedIds.length }})
        </el-button>
        <el-button
          v-hasPerm="['{$permPrefix}:create']"
          :icon="Plus"
          type="primary"
          @click="handleCreateClick()"
        >
          新增
        </el-button>
      </TableToolbar>

      <div class="page-table-wrapper">
      <el-table
        v-loading="loading"
        class="page-table"
        :data="list"
        height="100%"
        highlight-current-row
        border
        @selection-change="handleSelectionChange"
      >
        <el-table-column type="selection" width="55" align="center" />
{$tableColumns}
        <el-table-column fixed="right" label="操作" width="180">
          <template #default="scope">
            <el-button
              v-hasPerm="['{$permPrefix}:update']"
              type="primary"
              size="small"
              link
              @click="handleEditClick(String(scope.row.id))"
            >
              编辑
            </el-button>
            <el-button
              v-hasPerm="['{$permPrefix}:delete']"
              type="danger"
              size="small"
              link
              @click="handleDelete(String(scope.row.id))"
            >
              删除
            </el-button>
          </template>
        </el-table-column>
      </el-table>
      </div>

      <Pagination
        v-if="total > 0"
        v-model:current-page="params.pageNum"
        v-model:page-size="params.pageSize"
        :total="total"
        @change="fetchData"
      />
    </el-card>

    <el-dialog
      v-model="dialog.visible"
      :title="dialog.title"
      width="600px"
      @close="closeDialog"
    >
      <el-form ref="dataFormRef" :model="formData" :rules="rules" label-width="100px">
{$formItems}
      </el-form>
      <template #footer>
        <div class="dialog-footer">
          <el-button type="primary" @click="handleSubmit">确定</el-button>
          <el-button @click="closeDialog">取消</el-button>
        </div>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { useFullscreen } from "@vueuse/core";
import { ElMessage, ElMessageBox } from "element-plus";
import { Plus } from "@element-plus/icons-vue";
import SearchForm from "@/components/SearchForm/index.vue";
import TableToolbar from "@/components/TableToolbar/index.vue";
import { usePageTable, useTableSelection } from "@/composables";
import {$entityName}API from "@/api/{$moduleName}/{$entityKebab}";

defineOptions({
  name: "{$entityName}",
  inheritAttrs: false,
});

const searchFormRef = ref();
const dataFormRef = ref();
const tableWrapperRef = ref(null);
const { toggle: toggleFullscreen } = useFullscreen(tableWrapperRef);

const initialFormData = reactive({});

const { loading, list, total, params, fetchData, handleQuery, handleResetQuery } = usePageTable({
  initialParams: {
    pageNum: 1,
    pageSize: 10,
  },
  request: {$entityName}API.getPage,
  onBeforeReset: () => searchFormRef.value?.resetFields(),
});

const { selectedIds, hasSelection, handleSelectionChange } = useTableSelection();

const dialog = reactive({
  title: "",
  visible: false,
});

const formData = reactive({});

const rules = reactive({
{$rules}
});

/**
 * 打开表单弹窗
 */
function openDialog() {
  dialog.visible = true;
}

/**
 * 关闭弹窗并重置表单
 */
function closeDialog() {
  dialog.visible = false;
  resetForm();
}

/**
 * 重置表单
 */
function resetForm() {
  dataFormRef.value?.resetFields();
  dataFormRef.value?.clearValidate();
  Object.keys(formData).forEach((key) => {
    delete formData[key];
  });
  Object.assign(formData, initialFormData);
}

/**
 * 打开新增弹窗
 */
async function handleCreateClick() {
  dialog.title = "新增{$businessName}";
  openDialog();
}

/**
 * 打开编辑弹窗并回填数据
 */
async function handleEditClick(id) {
  dialog.title = "修改{$businessName}";
  const data = await {$entityName}API.getFormData(id);
  Object.assign(formData, data);
  openDialog();
}

/**
 * 提交{$businessName}表单
 */
async function handleSubmit() {
  const valid = await dataFormRef.value?.validate().then(
    () => true,
    () => false
  );
  if (!valid) return;

  loading.value = true;
  try {
    const id = formData.id;
    if (id) {
      await {$entityName}API.update(id, formData);
      ElMessage.success("修改成功");
    } else {
      await {$entityName}API.create(formData);
      ElMessage.success("新增成功");
    }
    closeDialog();
    handleResetQuery();
  } finally {
    loading.value = false;
  }
}

/**
 * 批量删除{$businessName}
 */
function handleBatchDelete() {
  handleDelete();
}

/**
 * 删除{$businessName}
 */
async function handleDelete(id) {
  const ids = id || selectedIds.value.join(",");
  if (!ids) {
    ElMessage.warning("请勾选删除项");
    return;
  }

  try {
    await ElMessageBox.confirm("确认删除已选中的数据项?", "警告", {
      confirmButtonText: "确定",
      cancelButtonText: "取消",
      type: "warning",
    });
  } catch {
    ElMessage.info("已取消删除");
    return;
  }

  loading.value = true;
  try {
    await {$entityName}API.deleteByIds(ids);
    ElMessage.success("删除成功");
    handleResetQuery();
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  handleQuery();
});
</script>
