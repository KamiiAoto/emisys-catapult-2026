<script setup>
// 確認の窓（「この質問を取り下げますか？」など）。App.vue に 1 つだけ置き、出すときは composables/useConfirm.js の confirmDialog を呼ぶ。
// <dialog> の showModal() で出すので、窓の外は押せず、Tab も窓の中だけを回る。閉じると、押したボタンへ戻る。
// 最初に選ばれているのは「キャンセル」。Enter を 2 回押してしまっても、取り下げなどが実行されないように
import { ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { currentConfirm } from '../../composables/useConfirm';
import BaseButton from './BaseButton.vue';

const dialog = ref(null);

// 中身を画面に入れた後で開く（開くときに、autofocus のボタンが選ばれるように）
watch(currentConfirm, () => {
    if (currentConfirm.value && !dialog.value.open) {
        dialog.value.showModal();
    } else if (!currentConfirm.value && dialog.value.open) {
        dialog.value.close();
    } else if (currentConfirm.value) {
        // 続けて次の窓に替わったとき
        dialog.value.querySelector('[autofocus]')?.focus();
    }
}, { flush: 'post' });

function answer(value) {
    currentConfirm.value?.answer(value);
}

// Esc や、スマホの「戻る」で閉じたとき。続けて次の窓を出したときは、前の窓の close が後から届くので、開いていれば何もしない
function onClose() {
    if (!dialog.value.open) {
        answer(false);
    }
}

// 窓を出すボタンをダブルクリックすると、2 回目が窓の中のボタンに当たり、読まないまま進むことがある。続けて押した 2 回目からは受け付けない
function ignoreDoubleClick(event) {
    if (event.detail > 1) {
        event.stopPropagation();
    }
}

// 窓を出したまま、ブラウザの「戻る」でほかの画面へ移ったときは、やめたことにする
const route = useRoute();
watch(() => route.path, () => answer(false));
</script>

<template>
    <dialog
        ref="dialog"
        class="m-auto w-[calc(100%-2rem)] max-w-md rounded-md bg-white text-gray-900 shadow-xl backdrop:bg-gray-900/50"
        aria-labelledby="confirm-title"
        :aria-describedby="currentConfirm?.text ? 'confirm-text' : undefined"
        @click.capture="ignoreDoubleClick"
        @click.self="answer(false)"
        @close="onClose"
    >
        <div
            v-if="currentConfirm"
            class="p-5"
        >
            <h2
                id="confirm-title"
                class="font-semibold leading-snug"
            >
                {{ currentConfirm.title }}
            </h2>
            <p
                v-if="currentConfirm.text"
                id="confirm-text"
                class="mt-2 text-sm leading-relaxed text-gray-700"
            >
                {{ currentConfirm.text }}
            </p>
            <div class="mt-5 flex flex-wrap justify-end gap-2">
                <BaseButton
                    variant="secondary"
                    autofocus
                    @click="answer(false)"
                >
                    {{ currentConfirm.cancel }}
                </BaseButton>
                <BaseButton
                    :variant="currentConfirm.danger ? 'danger' : 'primary'"
                    @click="answer(true)"
                >
                    {{ currentConfirm.ok }}
                </BaseButton>
            </div>
        </div>
    </dialog>
</template>
