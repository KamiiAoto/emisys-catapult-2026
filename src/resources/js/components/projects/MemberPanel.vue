<script setup>
// プロジェクトのメンバーと、メンバーを追加する欄（API 仕様 5-3・5-4）。
// - メンバーなら誰でも追加できる（2026-12-08 の決定）。追加できるのは、一度 GitHub でログインしたことがある人だけ
// - 入れた文字が「名前@ドメイン」の形ならメールアドレス、そうでなければ GitHub のユーザー名として送る（頭の @ は外す）
import { ref } from 'vue';
import { api } from '../../api/client';
import BaseButton from '../ui/BaseButton.vue';
import InfoTip from '../ui/InfoTip.vue';
import UiIcon from '../ui/UiIcon.vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    members: { type: Array, required: true },
});

const emit = defineEmits(['added']);

const who = ref('');
const adding = ref(false);
const errorText = ref('');
const doneText = ref('');

function toBody(text) {
    if (/^[^@\s]+@[^@\s]+$/.test(text)) {
        return { email: text };
    }
    return { github_login: text.replace(/^@/, '') };
}

async function addMember() {
    errorText.value = '';
    doneText.value = '';
    const text = who.value.trim();
    if (!text) {
        errorText.value = 'GitHub のユーザー名か、メールアドレスを入力してください。';
        return;
    }
    // 親は、追加したプロジェクトを今も出しているときだけ一覧に入れる（送った後に別のプロジェクトへ移ったとき）
    const projectId = props.projectId;
    adding.value = true;
    try {
        const res = await api.post(`/api/projects/${projectId}/members`, toBody(text));
        emit('added', res.data, projectId);
        doneText.value = `${res.data.name} さんを追加しました`;
        who.value = '';
    } catch (e) {
        if (e.status === 422) {
            // 見つからない・もうメンバー、など。送った方の項目名でメッセージが返る（5-4）
            errorText.value = e.body?.errors?.github_login?.[0] ?? e.body?.errors?.email?.[0] ?? e.message;
        } else {
            errorText.value = `追加できませんでした：${e.message}`;
        }
    } finally {
        adding.value = false;
    }
}
</script>


<template>
    <div class="card space-y-4 p-4 sm:p-5">
        <form
            class="flex flex-wrap items-end gap-3"
            novalidate
            @submit.prevent="addMember"
        >
            <div class="min-w-60 flex-1">
                <div class="flex items-center gap-1.5">
                    <label
                        for="member-who"
                        class="text-sm font-semibold"
                    >
                        GitHub のユーザー名 または メールアドレス
                    </label>
                    <InfoTip label="追加できる人">
                        このアプリに一度ログインした人だけ、追加できます。
                    </InfoTip>
                </div>
                <input
                    id="member-who"
                    v-model="who"
                    type="text"
                    class="mt-1.5 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                    :aria-invalid="errorText ? 'true' : undefined"
                >
            </div>
            <BaseButton
                type="submit"
                :loading="adding"
            >
                追加
            </BaseButton>
        </form>
        <p
            v-if="errorText"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>
        <p
            v-if="doneText"
            class="flex items-center gap-1.5 text-sm text-green-800"
            role="status"
        >
            <UiIcon name="check" />
            {{ doneText }}
        </p>
        <ul class="divide-y divide-gray-100 border-t border-gray-100 text-sm">
            <li
                v-for="member in members"
                :key="member.id"
                class="flex flex-wrap items-baseline gap-x-3 py-2.5"
            >
                <span class="font-medium">{{ member.name }}</span>
                <span class="text-gray-600">@{{ member.github_login }}</span>
                <span class="text-gray-600">{{ member.email }}</span>
            </li>
        </ul>
    </div>
</template>
