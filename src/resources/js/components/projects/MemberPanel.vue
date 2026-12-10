<script setup>
// プロジェクトのメンバーと、メンバーを足す欄（API 仕様 5-3・5-4）。
// - メンバーなら誰でも足せる（2026-12-08 の決定）。足せるのは、一度 GitHub でログインしたことがある人だけ
// - 入れた文字が「名前@ドメイン」の形ならメールアドレス、そうでなければ GitHub のユーザー名として送る（頭の @ は外す）
import { ref } from 'vue';
import { api } from '../../api/client';
import BaseButton from '../ui/BaseButton.vue';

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
        errorText.value = 'GitHub のユーザー名か、メールアドレスを入れてください。';
        return;
    }
    // 親は、足したプロジェクトを今も出しているときだけ一覧に入れる（送った後に別のプロジェクトへ移ったとき）
    const projectId = props.projectId;
    adding.value = true;
    try {
        const res = await api.post(`/api/projects/${projectId}/members`, toBody(text));
        emit('added', res.data, projectId);
        doneText.value = `${res.data.name} さんを足しました。`;
        who.value = '';
    } catch (e) {
        if (e.status === 422) {
            // 見つからない・もうメンバー、など。送った方の項目名でメッセージが返る（5-4）
            errorText.value = e.body?.errors?.github_login?.[0] ?? e.body?.errors?.email?.[0] ?? e.message;
        } else {
            errorText.value = `足せませんでした：${e.message}`;
        }
    } finally {
        adding.value = false;
    }
}
</script>

<template>
    <div class="space-y-4 rounded bg-white p-4 ring-1 ring-gray-200">
        <h2 class="text-base font-semibold">
            メンバー（{{ members.length }} 人）
        </h2>
        <ul class="divide-y divide-gray-100 text-sm">
            <li
                v-for="member in members"
                :key="member.id"
                class="flex flex-wrap items-baseline gap-x-3 py-2"
            >
                <span class="font-medium">{{ member.name }}</span>
                <span class="font-mono text-xs text-gray-600">@{{ member.github_login }}</span>
                <span class="text-xs text-gray-500">{{ member.email }}</span>
            </li>
        </ul>

        <form
            class="flex flex-wrap items-end gap-3"
            novalidate
            @submit.prevent="addMember"
        >
            <div class="min-w-64 flex-1">
                <label
                    for="member-who"
                    class="block text-sm font-medium"
                >
                    足す人の GitHub のユーザー名か、メールアドレス
                </label>
                <input
                    id="member-who"
                    v-model="who"
                    type="text"
                    placeholder="hanako-dev"
                    class="mt-1 block w-full rounded border-0 px-3 py-2 text-sm ring-1 ring-inset ring-gray-300 focus:ring-2 focus:ring-blue-600"
                    :aria-invalid="errorText ? 'true' : undefined"
                >
            </div>
            <BaseButton
                type="submit"
                variant="secondary"
                :loading="adding"
            >
                足す
            </BaseButton>
        </form>
        <p class="text-xs text-gray-500">
            足せるのは、一度ログインしたことがある人だけです。見つからないときは、その人に一度ログインしてもらってください。
        </p>
        <p
            v-if="errorText"
            class="text-sm text-red-700"
            role="alert"
        >
            {{ errorText }}
        </p>
        <p
            v-if="doneText"
            class="text-sm text-green-800"
            role="status"
        >
            ✓ {{ doneText }}
        </p>
    </div>
</template>
