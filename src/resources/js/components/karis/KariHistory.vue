<script setup>
// 仮置きの状態の履歴（6-2 の history）。新しい順。1 件を、状態・操作（だれが何をしたか）・日時の 3 列で出し、メモがあれば下に足す。
// 列の幅はいちばん長い行に合わせ、全部の行でそろえる（subgrid）。スマホの幅では、状態だけを上の行に分ける
import { KARI_HISTORY_CAUSE } from '../../constants/status';
import { formatDateTime } from '../../utils/datetime';
import StatusBadge from '../ui/StatusBadge.vue';

defineProps({
    rows: { type: Array, required: true },
});
</script>

<template>
    <ol class="grid grid-cols-[1fr_auto] gap-x-6 divide-y divide-gray-100 text-sm sm:grid-cols-[auto_1fr_auto]">
        <li
            v-for="row in rows"
            :key="row.id"
            class="col-span-full grid grid-cols-subgrid items-center gap-y-1.5 py-3 first:pt-0 last:pb-0"
        >
            <span class="inline-flex items-center gap-1.5 max-sm:col-span-full">
                <template v-if="row.from_status">
                    <StatusBadge
                        kind="kari"
                        :value="row.from_status"
                    />
                    <span aria-label="から">→</span>
                </template>
                <StatusBadge
                    kind="kari"
                    :value="row.to_status"
                />
            </span>
            <span>
                {{ KARI_HISTORY_CAUSE[row.cause] ?? row.cause }}
                <span
                    v-if="row.changed_by"
                    class="inline-block"
                >（{{ row.changed_by.name }}）</span>
            </span>
            <time
                :datetime="row.created_at"
                class="whitespace-nowrap tabular-nums text-gray-600"
            >{{ formatDateTime(row.created_at) }}</time>
            <p
                v-if="row.note"
                class="col-span-full text-gray-700 sm:col-start-2"
            >
                {{ row.note }}
            </p>
        </li>
    </ol>
</template>
