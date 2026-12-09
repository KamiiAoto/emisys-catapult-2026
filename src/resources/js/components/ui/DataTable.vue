<script setup>
// 共通の表。列（columns）と行（rows）を渡す。
// 例：
//   <DataTable :columns="[{ key: 'name', label: '名前' }, { key: 'status', label: '状態' }]" :rows="karis">
//       <template #cell-status="{ row }">
//           <StatusBadge kind="kari" :value="row.status" />
//       </template>
//   </DataTable>
// セルの中身を変えたい列は「#cell-列の key」の枠で書く。書かなければ値をそのまま出す。
defineProps({
    columns: { type: Array, required: true },
    rows: { type: Array, required: true },
    rowKey: { type: String, default: 'id' },
    emptyText: { type: String, default: 'まだありません' },
});
</script>

<template>
    <div class="overflow-x-auto rounded border border-gray-200">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th
                        v-for="col in columns"
                        :key="col.key"
                        scope="col"
                        class="whitespace-nowrap px-3 py-2 text-left font-medium text-gray-700"
                    >
                        {{ col.label }}
                    </th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 bg-white">
                <tr v-if="rows.length === 0">
                    <td
                        :colspan="columns.length"
                        class="px-3 py-6 text-center text-gray-500"
                    >
                        {{ emptyText }}
                    </td>
                </tr>
                <tr
                    v-for="row in rows"
                    :key="row[rowKey]"
                >
                    <td
                        v-for="col in columns"
                        :key="col.key"
                        class="px-3 py-2 align-top"
                    >
                        <slot
                            :name="`cell-${col.key}`"
                            :row="row"
                            :value="row[col.key]"
                        >
                            {{ row[col.key] }}
                        </slot>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
