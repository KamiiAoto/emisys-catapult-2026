<script setup>
// 共通のボタン。見た目は variant で選ぶ。
// 例：<BaseButton @click="save">保存</BaseButton>
//     <BaseButton variant="secondary" :loading="saving">送る</BaseButton>   ← 送っている間は押せない
//     <BaseButton to="/projects">一覧へ</BaseButton>                       ← 画面の移動（vue-router）
//     <BaseButton href="/auth/github">GitHub でログイン</BaseButton>        ← サーバの URL へ移る（ページごと読み直す）
import { computed } from 'vue';
import { RouterLink } from 'vue-router';

const props = defineProps({
    variant: {
        type: String,
        default: 'primary',
        validator: (v) => ['primary', 'secondary', 'danger'].includes(v),
    },
    type: { type: String, default: 'button' },
    to: { type: [String, Object], default: null },
    href: { type: String, default: null },
    loading: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});

const VARIANTS = {
    primary: 'bg-blue-600 text-white hover:bg-blue-700',
    secondary: 'bg-white text-gray-800 ring-1 ring-inset ring-gray-300 hover:bg-gray-50',
    danger: 'bg-red-600 text-white hover:bg-red-700',
};

const tag = computed(() => {
    if (props.to) {
        return RouterLink;
    }
    return props.href ? 'a' : 'button';
});

// 要素ごとに付ける属性（button の type と disabled は、リンクには付けない）
const attrs = computed(() => {
    if (props.to) {
        return { to: props.to };
    }
    if (props.href) {
        return { href: props.href };
    }
    return { type: props.type, disabled: props.disabled || props.loading };
});
</script>

<template>
    <component
        :is="tag"
        v-bind="attrs"
        :aria-busy="loading || undefined"
        class="inline-flex items-center justify-center gap-2 rounded px-4 py-2 text-sm font-medium focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600 disabled:cursor-not-allowed disabled:opacity-50"
        :class="VARIANTS[variant]"
    >
        <span
            v-if="loading"
            class="size-4 animate-spin rounded-full border-2 border-current border-t-transparent"
            aria-hidden="true"
        />
        <slot />
    </component>
</template>
