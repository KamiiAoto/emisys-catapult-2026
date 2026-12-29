<script setup>
// 画面の中で使う小さいアイコン（線の太さと大きさをそろえる）。飾りなので読み上げない＝意味は、隣の文字か aria-label で伝える。
// 例：<UiIcon name="external" />
defineProps({
    name: {
        type: String,
        required: true,
        validator: (v) => ['info', 'external', 'check', 'warning', 'close', 'plus', 'copy', 'back', 'search'].includes(v),
    },
});
</script>

<template>
    <svg
        viewBox="0 0 20 20"
        class="size-4 shrink-0"
        fill="none"
        stroke="currentColor"
        stroke-width="1.6"
        stroke-linecap="round"
        stroke-linejoin="round"
        aria-hidden="true"
    >
        <template v-if="name === 'info'">
            <circle
                cx="10"
                cy="10"
                r="7.2"
            />
            <path d="M10 9.2v4.3M10 6.5v.1" />
        </template>
        <path
            v-else-if="name === 'external'"
            d="M8 4.5H5.6c-.9 0-1.6.7-1.6 1.6v8.3c0 .9.7 1.6 1.6 1.6h8.3c.9 0 1.6-.7 1.6-1.6V12M11.5 4H16v4.5M16 4l-6.8 6.8"
        />
        <path
            v-else-if="name === 'check'"
            d="m4.8 10.6 3.4 3.4 7-7.6"
        />
        <path
            v-else-if="name === 'warning'"
            d="M10 3.6 2.9 16h14.2L10 3.6ZM10 8.6v3.2M10 13.9v.1"
        />
        <path
            v-else-if="name === 'close'"
            d="m5.8 5.8 8.4 8.4M14.2 5.8l-8.4 8.4"
        />
        <path
            v-else-if="name === 'plus'"
            d="M10 4.5v11M4.5 10h11"
        />
        <path
            v-else-if="name === 'copy'"
            d="M7.5 7.5h7.4c.6 0 1.1.5 1.1 1.1v7.3c0 .6-.5 1.1-1.1 1.1H7.5c-.6 0-1.1-.5-1.1-1.1V8.6c0-.6.5-1.1 1.1-1.1ZM4 12.5V4.6C4 4 4.5 3.5 5.1 3.5H12"
        />
        <path
            v-else-if="name === 'back'"
            d="M11.8 5 6.8 10l5 5"
        />
        <path
            v-else-if="name === 'search'"
            d="M13.6 8.8a4.8 4.8 0 1 1-9.6 0 4.8 4.8 0 0 1 9.6 0ZM12.4 12.4l3.8 3.8"
        />
    </svg>
</template>
