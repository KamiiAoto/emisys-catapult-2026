<script setup>
// プロジェクト全体のコード構造マップ画面。
// - 既存の認証済み API（Sanctum SPA クッキー・ProjectPolicy::view）経由で保存済みグラフを取得する。
// - デフォルトは最新版に自動追従し、過去版は表示版セレクタで明示的に選んだ場合のみ表示する。
// - 処理中（processing）のあいだは IMPORT_POLL_MS 間隔で再取得し、完了後に最新マップへ自動更新する。
// - G7 検証済み候補（graph_review_candidates）の同一行・同一定数の全出現位置を保持したまま表示する。
import { computed, nextTick, onBeforeUnmount, ref, shallowReactive, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import { graphLayout } from '../components/graph/graphLayout.mjs';
import ProjectHeader from '../components/projects/ProjectHeader.vue';
import { useApiGet } from '../composables/useApiGet';
import { IMPORT_POLL_MS } from '../constants/import';

const route = useRoute();
const projectId = computed(() => String(route.params.project));
// 上の名前とタブに出す（5-3）。読めなくても、マップは出す
const { data: projectData, error: projectError } = useApiGet(() => `/api/projects/${projectId.value}`);

const imports = ref([]);
const selectedImport = ref('latest'); // 'latest' 自動追従 / 数値文字列は過去版の明示指定
const mapData = ref(null);
const loading = ref(true);
const apiError = ref(null); // { status, message }

const relationMode = ref('CALLS'); // 'CALLS' | 'CONTAINS' | 'BOTH'
const includePretrained = ref(false); // 人工初期教師データは明示オプトイン（既定 OFF）
const expandedClasses = ref(new Set());
const selection = ref(null); // { kind: 'node'|'kari'|'candidate'|'oos', id: string }
const showG5Modal = ref(false);
const canvasRef = ref(null);

const ROLE_LABELS = {
    upper_limit: '上限値',
    lower_limit: '下限値',
    time_boundary: '時刻境界',
    technical_guard: '技術的ガード',
    step_unit: '刻み・単位',
    unit_rate: '料金単価',
    business_multiplier: '業務倍率',
    technical_conversion: '技術的換算',
    unknown: '不明（保留）',
};
const DISPOSITION_LABELS = { pending: '未判定', accepted_as_kari: '仮置き採用', rejected_not_kari: '仮置き除外', deferred: '保留' };
const SPEC_LABELS = { undecided: '未決', confirmed: '確定', conflicting: '相反', needs_developer_check: '要開発者確認', not_applicable: '対象外' };
const REFLECTION_LABELS = { not_reflected: '未反映', reflected: '反映済み', not_needed: '不要', pending_review: '確認待ち' };

const precedentFormOpen = ref(false);
// 案件と候補DB IDごとに、閉鎖・再訪後もページ内で保存結果を保持する。
const saveResults = shallowReactive(new Map());
const saveResult = computed(() => saveResults.get(precedentTarget.value));
const precedentSaving = computed(() => saveResult.value?.status === 'pending');
const precedentSaveMessage = computed(() => saveResult.value?.message);
const precedentSaveError = computed(() => saveResult.value?.error);
const feedbackError = ref('');
const feedbackSavingId = ref(null);
const roleCorrectionDrafts = ref({});
const roleCorrectionSavingId = ref(null);
const adoptFormOpen = ref(false);
const pendingAdoptions = shallowReactive(new Set());
const adoptSaving = computed(() => pendingAdoptions.has(adoptTarget.value));
const adoptError = ref('');
const adoptForm = ref({ description: '', reason: '', confirmDistinct: false });
let adoptSession = 0;

// 同じ候補でも、閉じて再開したフォームには古い応答を反映しない。
watch(adoptFormOpen, () => {
    adoptSession++;
    adoptError.value = '';
}, { flush: 'sync' });

async function adoptCandidateAsKari() {
    const cand = selectedCandidate.value;
    const target = adoptTarget.value;
    const { description, reason, confirmDistinct } = adoptForm.value;
    const needsDistinctConfirmation = requiresDistinctConfirmation.value;
    if (!target || loading.value || !adoptFormOpen.value || adoptSaving.value
        || cand.adopted_kari_id || !description.trim()
        || (needsDistinctConfirmation && (!confirmDistinct || !Number.isSafeInteger(cand.overlapping_kari_id) || !reason.trim()))) {
        return;
    }
    const session = adoptSession;
    const isCurrent = () => !unmounted && session === adoptSession && target === adoptTarget.value
        && description === adoptForm.value.description && reason === adoptForm.value.reason
        && confirmDistinct === adoptForm.value.confirmDistinct;
    pendingAdoptions.add(target);
    adoptError.value = '';
    try {
        const payload = {
            description: description.trim(),
            reason: reason.trim() || null,
        };
        if (needsDistinctConfirmation) {
            payload.confirm_distinct = confirmDistinct;
            payload.overlapping_kari_id = cand.overlapping_kari_id;
        }
        await api.post(`/api/projects/${projectId.value}/structure-map/candidates/${cand.db_id}/adopt`, payload);
        if (isCurrent()) {
            adoptFormOpen.value = false;
            await fetchAll({ keepSelection: true });
        }
    } catch (e) {
        if (isCurrent()) {
            adoptError.value = e?.message || '仮置きとしての採用に失敗しました。';
        }
    } finally {
        pendingAdoptions.delete(target);
    }
}

// ページ内だけで下書きを保持。表示用IDが同じでも保存先が変われば別の下書き。
const precedentDrafts = new Map();
const precedentForm = ref(null);

function newPrecedentForm() {
    const predRole = selectedCandidate.value?.role_prediction?.predicted_role;
    return {
        title: '',
        value_role: predRole && predRole !== 'unknown' ? predRole : 'unknown',
        candidate_disposition: 'deferred',
        spec_decision_status: 'undecided',
        code_reflection_status: 'not_reflected',
        effective_evidence_types: '',
        conditions_to_verify: '',
        question_pattern: '',
        is_shared_pattern: false,
    };
}

function togglePrecedentForm() {
    const target = precedentTarget.value;
    if (!target) {
        precedentForm.value = null;
        return;
    }
    precedentForm.value = precedentDrafts.get(target) ?? newPrecedentForm();
    precedentDrafts.set(target, precedentForm.value);
    feedbackError.value = '';
    precedentFormOpen.value = !precedentFormOpen.value;
}

function splitLines(text) {
    return String(text ?? '')
        .split(/\r?\n/)
        .map((s) => s.trim())
        .filter((s) => s !== '');
}

async function savePrecedentFromCandidate() {
    const cand = selectedCandidate.value;
    const target = precedentTarget.value;
    if (!cand || !target || !precedentFormOpen.value || precedentSaving.value) {
        return;
    }
    const draft = precedentForm.value;
    const snapshot = { ...draft };
    const evidence = splitLines(snapshot.effective_evidence_types);
    const conditions = splitLines(snapshot.conditions_to_verify);
    const missing = [];
    if (!evidence.length) {
        missing.push('有効だった根拠種別（例：仕様書）');
    }
    if (!conditions.length) {
        missing.push('確認すべき条件（例：対象版が一致すること）');
    }
    if (missing.length) {
        saveResults.set(target, { error: missing.join('、') + 'を1行に1件ずつ入力してください。' });
        return;
    }
    const project = projectId.value;
    saveResults.set(target, { status: 'pending' });
    feedbackError.value = '';
    try {
        await api.post(`/api/projects/${projectId.value}/structure-map/candidates/${cand.db_id}/precedents`, {
            title: snapshot.title.trim() || `${cand.match_kind || 'direct'} 確認パターン`,
            value_role: snapshot.value_role || 'unknown',
            candidate_disposition: snapshot.candidate_disposition,
            spec_decision_status: snapshot.spec_decision_status,
            code_reflection_status: snapshot.code_reflection_status,
            effective_evidence_types: evidence,
            conditions_to_verify: conditions,
            question_pattern: snapshot.question_pattern.trim() || null,
            is_shared_pattern: Boolean(snapshot.is_shared_pattern),
        });
    } catch (e) {
        if (!unmounted) {
            saveResults.set(target, { error: e?.message || '参考事例の保存に失敗しました。' });
        }
        return;
    }
    if (unmounted) {
        return;
    }
    saveResults.set(target, { message: '確認方法の参考事例を保存しました（既定はプロジェクト専用・3状態独立記録）。' });
    // 入力確定イベントなどで送信内容と異なる下書きになった場合は残す。
    if (precedentDrafts.get(target) === draft && Object.keys(snapshot).every((key) => draft[key] === snapshot[key])) {
        precedentDrafts.delete(target);
        if (precedentTarget.value === target) {
            precedentFormOpen.value = false;
            precedentForm.value = null;
        }
    }
    if (projectId.value === project) {
        await fetchAll({ keepSelection: true });
    }
}

async function submitPrecedentFeedback(precedentId, verdict) {
    const cand = selectedCandidate.value;
    feedbackSavingId.value = precedentId;
    try {
        await api.patch(`/api/projects/${projectId.value}/precedents/${precedentId}`, {
            include_pretrained: includePretrained.value,
            feedback: {
                verdict,
                source_candidate_id: cand?.db_id ?? null,
            },
        });
        await fetchAll({ keepSelection: true });
    } catch (e) {
        feedbackError.value = e?.message || '評価の保存に失敗しました。';
    } finally {
        feedbackSavingId.value = null;
    }
}

async function correctPrecedentRole(precedentId) {
    const newRole = roleCorrectionDrafts.value[precedentId];
    if (!newRole) {
        return;
    }
    roleCorrectionSavingId.value = precedentId;
    try {
        await api.patch(`/api/projects/${projectId.value}/precedents/${precedentId}`, {
            value_role: newRole,
        });
        await fetchAll({ keepSelection: true });
    } catch (e) {
        feedbackError.value = e?.message || '役割訂正の保存に失敗しました。';
    } finally {
        roleCorrectionSavingId.value = null;
    }
}

function togglePretrained() {
    includePretrained.value = !includePretrained.value;
    fetchAll({ keepSelection: true });
}

let pollTimer = null;
let fetchSeq = 0;
let unmounted = false;

const COLORS = {
    kari: { stroke: '#ea580c', fill: '#fff7ed', header: '#ffedd5', text: '#9a3412', badge: '#ea580c' },
    cand: { stroke: '#7c3aed', fill: '#f5f3ff', header: '#ede9fe', text: '#5b21b6', badge: '#7c3aed' },
    related: { stroke: '#2563eb', fill: '#eff6ff', header: '#dbeafe', text: '#1e40af', badge: '#2563eb' },
    normal: { stroke: '#64748b', fill: '#ffffff', header: '#f1f5f9', text: '#0f172a', badge: '#64748b' },
    selectedRing: '#0f172a',
    edgeConfirmed: '#475569',
    edgeCandidate: '#7c3aed',
    edgeRelated: '#2563eb',
    edgeContains: '#64748b',
};

function truncate(str, max) {
    const s = String(str ?? '');
    return s.length > max ? `${s.slice(0, max - 1)}…` : s;
}

function stopPolling() {
    if (pollTimer !== null) {
        clearTimeout(pollTimer);
        pollTimer = null;
    }
}

function schedulePollingIfNeeded() {
    stopPolling();
    if (
        !unmounted
        && selectedImport.value === 'latest'
        && mapData.value?.analysis_status === 'processing'
        && !apiError.value
    ) {
        pollTimer = setTimeout(() => {
            fetchAll({ keepSelection: true });
        }, IMPORT_POLL_MS);
    }
}

async function fetchAll({ keepSelection = false } = {}) {
    const seq = ++fetchSeq;
    const targetProjectId = projectId.value;
    const targetImport = selectedImport.value;
    if (!keepSelection) {
        loading.value = true;
    }
    apiError.value = null;

    try {
        const params = [];
        if (targetImport !== 'latest') {
            params.push(`import_id=${encodeURIComponent(targetImport)}`);
        }
        params.push(`include_pretrained=${includePretrained.value ? '1' : '0'}`);
        const mapPath = `/api/projects/${targetProjectId}/structure-map?${params.join('&')}`;
        const [importsRes, mapRes] = await Promise.all([
            api.get(`/api/projects/${targetProjectId}/imports`),
            api.get(mapPath),
        ]);
        if (unmounted || seq !== fetchSeq) {
            return;
        }
        imports.value = Array.isArray(importsRes?.data) ? importsRes.data : [];
        if (
            targetImport !== 'latest'
            && !imports.value.some((i) => String(i.id) === targetImport)
        ) {
            selectedImport.value = 'latest';
        }
        mapData.value = mapRes?.data ?? null;

        if (!keepSelection) {
            expandedClasses.value = new Set();
            selection.value = null;
        } else if (selection.value) {
            if (!selectionStillExists(selection.value, mapData.value)) {
                selection.value = null;
            }
        }
        schedulePollingIfNeeded();
    } catch (e) {
        if (unmounted || seq !== fetchSeq) {
            return;
        }
        stopPolling();
        mapData.value = null;
        apiError.value = {
            status: e?.status ?? 0,
            message: e?.message || '構造マップの取得に失敗しました。',
        };
    } finally {
        if (!unmounted && seq === fetchSeq) {
            loading.value = false;
        }
    }
}

function selectionStillExists(sel, data) {
    if (!sel || !data) {
        return false;
    }
    if (sel.kind === 'node') {
        return (data.nodes || []).some((n) => n.id === sel.id);
    }
    if (sel.kind === 'kari') {
        return (data.karis || []).some((k) => String(k.location_id) === sel.id);
    }
    if (sel.kind === 'candidate') {
        return (data.candidates || []).some((c) => c.id === sel.id);
    }
    if (sel.kind === 'oos') {
        return (data.coverage?.unsupported || []).some((u) => u.path === sel.id);
    }
    return false;
}

watch(projectId, () => {
    mapData.value = null;
    selectedImport.value = 'latest';
    expandedClasses.value = new Set();
    selection.value = null;
    fetchAll({ keepSelection: false });
}, { immediate: true });

onBeforeUnmount(() => {
    unmounted = true;
    stopPolling();
});

function onImportChange(ev) {
    selectedImport.value = ev.target.value;
    fetchAll({ keepSelection: false });
}

function backToLatest() {
    selectedImport.value = 'latest';
    fetchAll({ keepSelection: false });
}

function toggleClass(classId) {
    const next = new Set(expandedClasses.value);
    if (next.has(classId)) {
        next.delete(classId);
    } else {
        next.add(classId);
    }
    expandedClasses.value = next;
    selection.value = { kind: 'node', id: classId };
}

function expandAllClasses() {
    const next = new Set();
    for (const n of nodes.value) {
        if (n.type === 'CLASS') {
            next.add(n.id);
        }
    }
    expandedClasses.value = next;
}

function collapseAllClasses() {
    expandedClasses.value = new Set();
}

function resetView() {
    selection.value = null;
}

function scrollNodeIntoView(nodeId) {
    if (!nodeId || !canvasRef.value) {
        return;
    }
    const escaped = typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
        ? CSS.escape(nodeId)
        : String(nodeId).replaceAll('"', '\\"');
    const target = canvasRef.value.querySelector(`[data-node-id="${escaped}"]`);
    if (target && typeof target.scrollIntoView === 'function') {
        target.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
    }
}

function selectAndRevealNode(nodeId) {
    const n = nodes.value.find((x) => x.id === nodeId);
    if (!n) {
        return;
    }
    if (n.type === 'METHOD' && n.parentId) {
        const next = new Set(expandedClasses.value);
        next.add(n.parentId);
        expandedClasses.value = next;
    } else if (n.type === 'CLASS') {
        const next = new Set(expandedClasses.value);
        next.add(n.id);
        expandedClasses.value = next;
    }
    selection.value = { kind: 'node', id: nodeId };
    nextTick(() => scrollNodeIntoView(nodeId));
}

function selectKari(kari) {
    if (kari.node_id) {
        selectAndRevealNode(kari.node_id);
    }
    selection.value = { kind: 'kari', id: String(kari.location_id) };
    if (kari.node_id) {
        nextTick(() => scrollNodeIntoView(kari.node_id));
    }
}

function selectKariByLocationId(locationId) {
    const hit = karis.value.find((k) => k.location_id === locationId);
    if (hit) {
        selectKari(hit);
    }
}

function selectCandidate(cand) {
    if (cand.enclosing_node_id) {
        selectAndRevealNode(cand.enclosing_node_id);
    }
    selection.value = { kind: 'candidate', id: cand.id };
    if (cand.enclosing_node_id) {
        nextTick(() => scrollNodeIntoView(cand.enclosing_node_id));
    }
}

const nodes = computed(() => mapData.value?.nodes ?? []);
const edges = computed(() => mapData.value?.edges ?? []);
const karis = computed(() => (Array.isArray(mapData.value?.karis) ? mapData.value.karis : []));
const candidates = computed(() => (Array.isArray(mapData.value?.candidates) ? mapData.value.candidates : []));
const unsupportedPaths = computed(() => mapData.value?.coverage?.unsupported ?? []);

const analysisStatus = computed(() => mapData.value?.analysis_status ?? 'not_imported');
const isProcessing = computed(() => analysisStatus.value === 'processing');
const isFailedOrEmpty = computed(() => ['failed', 'not_generated', 'not_imported'].includes(analysisStatus.value));
const isShowingPast = computed(() => !apiError.value && mapData.value !== null && selectedImport.value !== 'latest' && !mapData.value.is_latest_import);

const fileNodes = computed(() => nodes.value.filter((n) => n.type === 'FILE'));
const nodeById = computed(() => new Map(nodes.value.map((n) => [n.id, n])));

function classesForFile(fileId) {
    return nodes.value.filter((n) => n.type === 'CLASS' && n.parentId === fileId);
}

function functionsForFile(fileId) {
    return nodes.value.filter((n) => n.type === 'FUNCTION' && n.parentId === fileId);
}

function methodsForClass(classId) {
    return nodes.value.filter((n) => n.type === 'METHOD' && n.parentId === classId);
}

function karisForNode(nodeId) {
    return karis.value.filter((k) => k.node_id === nodeId);
}

function karisInClassTree(classId) {
    const mids = new Set(methodsForClass(classId).map((m) => m.id));
    return karis.value.filter((k) => k.node_id === classId || mids.has(k.node_id));
}

function karisInFileTree(fileId) {
    const idSet = new Set([fileId]);
    for (const cls of classesForFile(fileId)) {
        idSet.add(cls.id);
        for (const m of methodsForClass(cls.id)) {
            idSet.add(m.id);
        }
    }
    for (const fn of functionsForFile(fileId)) {
        idSet.add(fn.id);
    }
    return karis.value.filter((k) => k.node_id && idSet.has(k.node_id));
}

function candidatesForNode(nodeId) {
    return candidates.value.filter((c) => c.enclosing_node_id === nodeId);
}

function candidatesInClassTree(classId) {
    const mids = new Set(methodsForClass(classId).map((m) => m.id));
    return candidates.value.filter((c) => c.enclosing_node_id === classId || mids.has(c.enclosing_node_id));
}

function candidatesInFileTree(fileId) {
    const idSet = new Set([fileId]);
    for (const cls of classesForFile(fileId)) {
        idSet.add(cls.id);
        for (const m of methodsForClass(cls.id)) {
            idSet.add(m.id);
        }
    }
    for (const fn of functionsForFile(fileId)) {
        idSet.add(fn.id);
    }
    return candidates.value.filter((c) => c.enclosing_node_id && idSet.has(c.enclosing_node_id));
}

const anchorNodeId = computed(() => {
    const sel = selection.value;
    if (!sel) {
        return null;
    }
    if (sel.kind === 'node') {
        return sel.id;
    }
    if (sel.kind === 'kari') {
        return karis.value.find((k) => String(k.location_id) === sel.id)?.node_id ?? null;
    }
    if (sel.kind === 'candidate') {
        return candidates.value.find((c) => c.id === sel.id)?.enclosing_node_id ?? null;
    }
    return null;
});

const relatedInfo = computed(() => {
    const related = new Set();
    const relatedEdgeIds = new Set();
    const anchor = anchorNodeId.value;
    if (!anchor) {
        return { related, relatedEdgeIds };
    }
    const activeTypes = relationMode.value === 'BOTH' ? new Set(['CALLS', 'CONTAINS']) : new Set([relationMode.value]);
    const anchorNode = nodeById.value.get(anchor);
    const callAnchors = new Set([anchor]);
    if (anchorNode && activeTypes.has('CALLS')) {
        if (anchorNode.type === 'CLASS') {
            methodsForClass(anchorNode.id).forEach((m) => callAnchors.add(m.id));
        }
        if (anchorNode.type === 'FILE') {
            for (const cls of classesForFile(anchorNode.id)) {
                callAnchors.add(cls.id);
                methodsForClass(cls.id).forEach((m) => callAnchors.add(m.id));
            }
            for (const fn of functionsForFile(anchorNode.id)) {
                callAnchors.add(fn.id);
            }
        }
    }
    for (const e of edges.value) {
        if (!activeTypes.has(e.type)) {
            continue;
        }
        const matchSet = e.type === 'CALLS' ? callAnchors : new Set([anchor]);
        if (matchSet.has(e.source)) {
            related.add(e.target);
            relatedEdgeIds.add(e.id);
        } else if (matchSet.has(e.target)) {
            related.add(e.source);
            relatedEdgeIds.add(e.id);
        }
    }
    related.delete(anchor);
    if (anchorNode?.type === 'CLASS') {
        methodsForClass(anchorNode.id).forEach((m) => related.delete(m.id));
    }
    return { related, relatedEdgeIds };
});

function cardStyle(nodeId, isClassLevel) {
    const ks = isClassLevel ? karisInClassTree(nodeId) : karisForNode(nodeId);
    const cs = isClassLevel ? candidatesInClassTree(nodeId) : candidatesForNode(nodeId);
    const rel = relatedInfo.value.related;
    const isRelated = rel.has(nodeId) || (isClassLevel && methodsForClass(nodeId).some((m) => rel.has(m.id)));
    const isSelected = anchorNodeId.value === nodeId;
    if (isRelated && !isSelected) {
        return { ...COLORS.related, tone: 'related' };
    }
    if (ks.length > 0 && cs.length > 0) {
        return { ...COLORS.kari, tone: 'dual' };
    }
    if (ks.length > 0) {
        return { ...COLORS.kari, tone: 'kari' };
    }
    if (cs.length > 0) {
        return { ...COLORS.cand, tone: 'cand' };
    }
    return { ...COLORS.normal, tone: 'normal' };
}

function fileCardStyle(fileId) {
    const ks = karisInFileTree(fileId);
    const cs = candidatesInFileTree(fileId);
    const rel = relatedInfo.value.related;
    const childIds = [
        fileId,
        ...classesForFile(fileId).flatMap((c) => [c.id, ...methodsForClass(c.id).map((m) => m.id)]),
        ...functionsForFile(fileId).map((fn) => fn.id),
    ];
    const isRelated = childIds.some((id) => rel.has(id)) && !childIds.includes(anchorNodeId.value);
    if (isRelated) {
        return { ...COLORS.related, tone: 'related' };
    }
    if (ks.length > 0 && cs.length > 0) {
        return { ...COLORS.kari, tone: 'dual' };
    }
    if (ks.length > 0) {
        return { ...COLORS.kari, tone: 'kari' };
    }
    if (cs.length > 0) {
        return { ...COLORS.cand, tone: 'cand' };
    }
    return { ...COLORS.normal, tone: 'normal' };
}

function getClassSlot(classDisplayName, index) {
    const known = {
        CancellationPolicy: { col: 0, row: 0 },
        ReservationRules: { col: 0, row: 1 },
        PriceCalculator: { col: 1, row: 0 },
        Reservation: { col: 1, row: 1 },
    };
    return known[classDisplayName] ?? { col: index % 2, row: Math.floor(index / 2) };
}

function headerPath(width, height, headerH, expanded) {
    if (expanded) {
        return `M 0 11 Q 0 0 11 0 H ${width - 11} Q ${width} 0 ${width} 11 V ${headerH} H 0 Z`;
    }
    return `M 0 11 Q 0 0 11 0 H ${width - 11} Q ${width} 0 ${width} 11 V ${height - 11} Q ${width} ${height} ${width - 11} ${height} H 11 Q 0 ${height} 0 ${height - 11} Z`;
}

// ファイル／クラス／関数単位レイアウト（CALLS / BOTH モード）
// - 単一クラスかつトップレベル関数なしのファイルは従来のコンパクト表示を維持
// - 複数クラス・トップレベル関数あり／関数のみのファイルはファイルカード内に全クラス・全関数を展開表示
const callLayout = computed(() => {
    const CARD_W = 376;
    const COL_GAP = 120;
    const ROW_GAP = 40;
    const PAD_X = 96;
    const PAD_Y = 28;
    const HEADER_H = 74;

    const buildClassBlock = (cls, localY, w) => {
        const methods = methodsForClass(cls.id);
        const expanded = expandedClasses.value.has(cls.id);
        const classDirectKaris = karisForNode(cls.id);
        const methodEntries = [];
        let directKariBox = null;
        let cy = localY + 46;
        if (expanded) {
            if (classDirectKaris.length > 0) {
                const boxH = 24 + classDirectKaris.length * 24;
                directKariBox = { y: cy, h: boxH, items: classDirectKaris };
                cy += boxH + 8;
            }
            for (const m of methods) {
                const mk = karisForNode(m.id);
                const mc = candidatesForNode(m.id);
                const mh = 42 + (mk.length > 0 ? 22 : 0) + (mc.length > 0 ? mc.length * 24 + 6 : 0);
                methodEntries.push({
                    node: m,
                    localX: 20,
                    localY: cy,
                    w: w - 40,
                    h: mh,
                    karis: mk,
                    candidates: mc,
                });
                cy += mh + 8;
            }
            if (methods.length === 0 && !directKariBox) {
                cy += 4;
            }
        }
        return {
            cls,
            methods,
            expanded,
            localX: 12,
            localY,
            w: w - 24,
            h: Math.max(46, cy - localY + (expanded ? 2 : 0)),
            directKariBox,
            methodEntries,
        };
    };

    const items = fileNodes.value.map((fileNode, idx) => {
        const classes = classesForFile(fileNode.id);
        const functions = functionsForFile(fileNode.id);
        const isSimpleSingleClass = classes.length === 1 && functions.length === 0;
        const primaryCls = isSimpleSingleClass ? classes[0] : null;
        const methods = primaryCls ? methodsForClass(primaryCls.id) : [];
        const expanded = isSimpleSingleClass ? expandedClasses.value.has(primaryCls.id) : true;
        const slot = getClassSlot(primaryCls ? primaryCls.displayName : fileNode.displayName, idx);

        if (isSimpleSingleClass) {
            const classDirectKaris = karisForNode(primaryCls.id);
            const methodEntries = [];
            let directKariBox = null;
            if (expanded) {
                let cy = HEADER_H + 10;
                if (classDirectKaris.length > 0) {
                    const boxH = 24 + classDirectKaris.length * 24;
                    directKariBox = { y: cy, h: boxH, items: classDirectKaris };
                    cy += boxH + 10;
                }
                for (const m of methods) {
                    const mk = karisForNode(m.id);
                    const mc = candidatesForNode(m.id);
                    const mh = 42 + (mk.length > 0 ? 22 : 0) + (mc.length > 0 ? mc.length * 24 + 6 : 0);
                    methodEntries.push({
                        node: m,
                        localX: 12,
                        localY: cy,
                        w: CARD_W - 24,
                        h: mh,
                        karis: mk,
                        candidates: mc,
                    });
                    cy += mh + 10;
                }
                const bodyH = cy - HEADER_H;
                return {
                    mode: 'single_class',
                    fileNode,
                    cls: primaryCls,
                    classes,
                    functions,
                    methods,
                    expanded,
                    slot,
                    width: CARD_W,
                    height: HEADER_H + bodyH,
                    headerH: HEADER_H,
                    directKariBox,
                    methodEntries,
                    classBlocks: [],
                    functionEntries: [],
                };
            }
            return {
                mode: 'single_class',
                fileNode,
                cls: primaryCls,
                classes,
                functions,
                methods,
                expanded: false,
                slot,
                width: CARD_W,
                height: HEADER_H,
                headerH: HEADER_H,
                directKariBox: null,
                methodEntries: [],
                classBlocks: [],
                functionEntries: [],
            };
        }

        // 複数クラス or トップレベル関数を含むファイル / 関数のみのファイル / 空ファイル
        let cy = HEADER_H + 10;
        const classBlocks = [];
        for (const cls of classes) {
            const blk = buildClassBlock(cls, cy, CARD_W);
            classBlocks.push(blk);
            cy += blk.h + 10;
        }
        const functionEntries = [];
        for (const fn of functions) {
            const fk = karisForNode(fn.id);
            const fc = candidatesForNode(fn.id);
            const fh = 42 + (fk.length > 0 ? 22 : 0) + (fc.length > 0 ? fc.length * 24 + 6 : 0);
            functionEntries.push({
                node: fn,
                localX: 12,
                localY: cy,
                w: CARD_W - 24,
                h: fh,
                karis: fk,
                candidates: fc,
            });
            cy += fh + 10;
        }
        const hasBody = classBlocks.length > 0 || functionEntries.length > 0;
        return {
            mode: 'file_multi',
            fileNode,
            cls: null,
            classes,
            functions,
            methods: [],
            expanded: hasBody,
            slot,
            width: CARD_W,
            height: hasBody ? cy : HEADER_H,
            headerH: HEADER_H,
            directKariBox: null,
            methodEntries: [],
            classBlocks,
            functionEntries,
        };
    });

    const cols = [...new Set(items.map((it) => it.slot.col))].sort((a, b) => a - b);
    const colIndexMap = new Map(cols.map((c, i) => [c, i]));
    const colBuckets = new Map();
    for (const it of items) {
        const ci = colIndexMap.get(it.slot.col);
        if (!colBuckets.has(ci)) {
            colBuckets.set(ci, []);
        }
        colBuckets.get(ci).push(it);
    }

    let maxH = 0;
    const cards = [];
    const fileBoxes = new Map();
    const classBoxes = new Map();
    const methodBoxes = new Map();
    const functionBoxes = new Map();
    for (const bucket of colBuckets.values()) {
        bucket.sort((a, b) => a.slot.row - b.slot.row);
        let yCursor = PAD_Y;
        for (const it of bucket) {
            const x = PAD_X + colIndexMap.get(it.slot.col) * (CARD_W + COL_GAP);
            const y = yCursor;
            const card = { ...it, x, y };
            cards.push(card);
            fileBoxes.set(it.fileNode.id, { id: it.fileNode.id, x, y, width: it.width, height: it.height, cx: x + it.width / 2, cy: y + it.height / 2 });
            if (it.mode === 'single_class' && it.cls) {
                classBoxes.set(it.cls.id, { id: it.cls.id, x, y, width: it.width, height: it.height, cx: x + it.width / 2, cy: y + it.height / 2 });
                for (const me of it.methodEntries) {
                    methodBoxes.set(me.node.id, {
                        id: me.node.id,
                        x: x + me.localX,
                        y: y + me.localY,
                        width: me.w,
                        height: me.h,
                        cx: x + me.localX + me.w / 2,
                        cy: y + me.localY + me.h / 2,
                    });
                }
            } else {
                for (const blk of it.classBlocks) {
                    classBoxes.set(blk.cls.id, {
                        id: blk.cls.id,
                        x: x + blk.localX,
                        y: y + blk.localY,
                        width: blk.w,
                        height: blk.h,
                        cx: x + blk.localX + blk.w / 2,
                        cy: y + blk.localY + blk.h / 2,
                    });
                    for (const me of blk.methodEntries) {
                        methodBoxes.set(me.node.id, {
                            id: me.node.id,
                            x: x + me.localX,
                            y: y + me.localY,
                            width: me.w,
                            height: me.h,
                            cx: x + me.localX + me.w / 2,
                            cy: y + me.localY + me.h / 2,
                        });
                    }
                }
                for (const fe of it.functionEntries) {
                    functionBoxes.set(fe.node.id, {
                        id: fe.node.id,
                        x: x + fe.localX,
                        y: y + fe.localY,
                        width: fe.w,
                        height: fe.h,
                        cx: x + fe.localX + fe.w / 2,
                        cy: y + fe.localY + fe.h / 2,
                    });
                }
            }
            yCursor += it.height + ROW_GAP;
        }
        maxH = Math.max(maxH, yCursor - ROW_GAP + PAD_Y);
    }

    const totalW = Math.max(520, PAD_X * 2 + cols.length * CARD_W + Math.max(0, cols.length - 1) * COL_GAP);
    const totalH = Math.max(400, maxH);

    function mapToBox(id) {
        if (methodBoxes.has(id)) {
            return methodBoxes.get(id);
        }
        if (functionBoxes.has(id)) {
            return functionBoxes.get(id);
        }
        if (classBoxes.has(id)) {
            return classBoxes.get(id);
        }
        if (fileBoxes.has(id)) {
            return fileBoxes.get(id);
        }
        const n = nodeById.value.get(id);
        if (!n) {
            return null;
        }
        if (n.type === 'METHOD' && classBoxes.has(n.parentId)) {
            return classBoxes.get(n.parentId);
        }
        if (n.type === 'CLASS' && fileBoxes.has(n.parentId)) {
            return fileBoxes.get(n.parentId);
        }
        if (n.type === 'FUNCTION' && fileBoxes.has(n.parentId)) {
            return fileBoxes.get(n.parentId);
        }
        return null;
    }

    const grouped = new Map();
    for (const e of edges.value.filter((x) => x.type === 'CALLS')) {
        const src = mapToBox(e.source);
        const dst = mapToBox(e.target);
        if (!src || !dst) {
            continue;
        }
        const key = `${src.id}->${dst.id}:${e.status}`;
        if (!grouped.has(key)) {
            grouped.set(key, { key, src, dst, status: e.status, edges: [] });
        }
        grouped.get(key).edges.push(e);
    }

    const callEdges = [];
    for (const grp of grouped.values()) {
        const { key, src, dst, status, edges: list } = grp;
        const isSelf = src.id === dst.id;
        let pathD;
        let labelX;
        let labelY;
        if (isSelf) {
            const bx = src.x;
            const by = src.y + src.height / 2;
            pathD = `M ${bx} ${by - 12} C ${bx - 48} ${by - 38}, ${bx - 48} ${by + 38}, ${bx} ${by + 12}`;
            labelX = bx - 36;
            labelY = by;
        } else if (Math.abs(src.x - dst.x) < 10) {
            const isLeftCol = src.x < totalW / 2;
            const xEdge = isLeftCol ? src.x : src.x + src.width;
            const bow = isLeftCol ? -52 : 52;
            pathD = `M ${xEdge} ${src.cy} C ${xEdge + bow} ${src.cy}, ${xEdge + bow} ${dst.cy}, ${xEdge + (isLeftCol ? -2 : 2)} ${dst.cy}`;
            labelX = xEdge + (isLeftCol ? -46 : 46);
            labelY = (src.cy + dst.cy) / 2;
        } else {
            const goRight = dst.x > src.x;
            const x1 = goRight ? src.x + src.width : src.x;
            const x2 = goRight ? dst.x - 2 : dst.x + dst.width + 2;
            const cp = Math.max(60, Math.abs(x2 - x1) * 0.48);
            pathD = `M ${x1} ${src.cy} C ${goRight ? x1 + cp : x1 - cp} ${src.cy}, ${goRight ? x2 - cp : x2 + cp} ${dst.cy}, ${x2} ${dst.cy}`;
            labelX = (x1 + x2) / 2;
            labelY = (src.cy + dst.cy) / 2 - 8;
        }
        const label = list.length > 1 ? `CALLS ×${list.length}` : (list[0].site ? `L${list[0].site.line}` : 'CALLS');
        const labelW = Math.max(40, label.length * 7 + 12);
        const isRel = list.some((e) => relatedInfo.value.relatedEdgeIds.has(e.id));
        callEdges.push({ key, status, pathD, labelX, labelY, label, labelW, isRel, list });
    }

    return { width: totalW, height: totalH, cards, callEdges };
});

// 包含ツリーレイアウト（CONTAINS モード）
const containsLayout = computed(() => {
    const PAD_X = 48;
    const PAD_Y = 36;
    const FILE_W = 215;
    const CLS_W = 200;
    const MTH_W = 225;
    const GAP_X = 64;
    const NODE_H = 44;
    const ROW_GAP = 16;
    const GROUP_GAP = 28;
    let y = PAD_Y;
    const pos = new Map();
    const items = [];
    for (const f of fileNodes.value) {
        const classes = classesForFile(f.id);
        const functions = functionsForFile(f.id);
        const groupStartY = y;
        let rowY = y;
        for (const cls of classes) {
            const methods = methodsForClass(cls.id);
            const clsRows = Math.max(1, methods.length);
            const clsH = clsRows * NODE_H + (clsRows - 1) * ROW_GAP;
            const clsMidY = rowY + clsH / 2 - NODE_H / 2;
            const cp = { node: cls, x: PAD_X + FILE_W + GAP_X, y: clsMidY, w: CLS_W, h: NODE_H };
            pos.set(cls.id, cp);
            items.push(cp);
            methods.forEach((m, i) => {
                const mp = { node: m, x: PAD_X + FILE_W + GAP_X + CLS_W + GAP_X, y: rowY + i * (NODE_H + ROW_GAP), w: MTH_W, h: NODE_H };
                pos.set(m.id, mp);
                items.push(mp);
            });
            rowY += clsH + ROW_GAP;
        }
        for (const fn of functions) {
            const fnp = { node: fn, x: PAD_X + FILE_W + GAP_X, y: rowY, w: CLS_W, h: NODE_H };
            pos.set(fn.id, fnp);
            items.push(fnp);
            rowY += NODE_H + ROW_GAP;
        }
        const totalRowsH = rowY > groupStartY ? (rowY - ROW_GAP - groupStartY) : NODE_H;
        const fileMidY = groupStartY + totalRowsH / 2 - NODE_H / 2;
        const fp = { node: f, x: PAD_X, y: fileMidY, w: FILE_W, h: NODE_H };
        pos.set(f.id, fp);
        items.push(fp);
        y = groupStartY + totalRowsH + GROUP_GAP;
    }
    const cEdges = [];
    for (const e of edges.value.filter((x) => x.type === 'CONTAINS')) {
        const a = pos.get(e.source);
        const b = pos.get(e.target);
        if (!a || !b) {
            continue;
        }
        const isRel = relatedInfo.value.relatedEdgeIds.has(e.id);
        cEdges.push({
            id: e.id,
            isRel,
            pathD: `M ${a.x + a.w} ${a.y + a.h / 2} C ${a.x + a.w + 32} ${a.y + a.h / 2}, ${b.x - 34} ${b.y + b.h / 2}, ${b.x - 2} ${b.y + b.h / 2}`,
        });
    }
    return {
        width: PAD_X * 2 + FILE_W + CLS_W + MTH_W + GAP_X * 2,
        height: Math.max(360, y + PAD_Y - GROUP_GAP),
        items,
        edges: cEdges,
    };
});

// 既存 graphLayout.mjs（無改造）による比較描画
const g5Layout = computed(() => {
    if (!showG5Modal.value || !mapData.value || analysisStatus.value !== 'succeeded') {
        return null;
    }
    try {
        const g5Nodes = nodes.value.map((n) => ({
            id: n.db_id,
            type: n.type,
            name: n.name,
            path: n.path,
            start_line: n.start_line,
            end_line: n.end_line,
        }));
        const g5Edges = edges.value.map((e) => ({
            id: e.db_id,
            source: e.source_db_id,
            target: e.target_db_id,
            type: e.type,
            status: e.status,
        }));
        const anchorDbId = anchorNodeId.value ? nodeById.value.get(anchorNodeId.value)?.db_id ?? null : null;
        const linkedDbIds = karis.value.map((k) => k.node_db_id).filter((id) => Number.isSafeInteger(id));
        return graphLayout({
            nodes: g5Nodes,
            edges: g5Edges,
            center: anchorDbId,
            truncated: Boolean(mapData.value.coverage?.truncated),
            link: { node_ids: [...new Set(linkedDbIds)] },
        });
    } catch {
        return null;
    }
});

// 右側インスペクタ用 computed
const selectedNode = computed(() => (selection.value?.kind === 'node' ? nodeById.value.get(selection.value.id) ?? null : null));
const selectedKari = computed(() => (selection.value?.kind === 'kari' ? karis.value.find((k) => String(k.location_id) === selection.value.id) ?? null : null));
const selectedCandidate = computed(() => (selection.value?.kind === 'candidate' ? candidates.value.find((c) => c.id === selection.value.id) ?? null : null));
const requiresDistinctConfirmation = computed(() => [
    'same_line_kari_overlap',
    'same_via_line_kari_overlap',
    'same_constant_kari_overlap',
].includes(selectedCandidate.value?.overlap_reason));
const adoptTarget = computed(() => {
    const candidate = selectedCandidate.value;
    const id = candidate?.db_id;
    return id ? JSON.stringify([
        projectId.value,
        id,
        selectedImport.value,
        mapData.value?.snapshot?.import_id ?? null,
        mapData.value?.snapshot?.graph_run_id ?? null,
        candidate.overlapping_kari_id ?? null,
        candidate.overlaps_kari_code ?? null,
        candidate.overlap_reason ?? null,
    ]) : null;
});

// 最新版の自動更新では、表示IDが同じまま候補の保存先が変わる場合がある。
watch([adoptTarget, selectedImport, () => mapData.value?.snapshot?.import_id, () => mapData.value?.snapshot?.graph_run_id], () => {
    adoptFormOpen.value = false;
    adoptError.value = '';
    adoptForm.value = { description: '', reason: '', confirmDistinct: false };
}, { flush: 'sync' });

const precedentTarget = computed(() => {
    const id = selectedCandidate.value?.db_id;
    return id ? JSON.stringify([projectId.value, id]) : null;
});

const precedentChecks = computed(() => (selectedCandidate.value?.precedent_match?.next_checks ?? [])
    .filter((check) => check.kind === 'evidence' || check.kind === 'condition'));

watch(precedentTarget, () => {
    precedentFormOpen.value = false;
    feedbackError.value = '';
    precedentForm.value = null;
}, { flush: 'sync' });

const selectedOos = computed(() => (selection.value?.kind === 'oos' ? unsupportedPaths.value.find((u) => u.path === selection.value.id) ?? null : null));

const sameCodeKaris = computed(() => {
    const k = selectedKari.value;
    if (!k) {
        return [];
    }
    return karis.value.filter((x) => x.code === k.code);
});

const kariCodeCounts = computed(() => {
    const map = new Map();
    for (const k of karis.value) {
        map.set(k.code, (map.get(k.code) ?? 0) + 1);
    }
    return map;
});

function hasDuplicateCode(code) {
    return (kariCodeCounts.value.get(code) ?? 0) > 1;
}

const sameSiteOccurrences = computed(() => {
    const c = selectedCandidate.value;
    if (!c?.site_group_key) {
        return [];
    }
    return candidates.value.filter((x) => x.site_group_key === c.site_group_key);
});

const selectedNodeRelations = computed(() => {
    const n = selectedNode.value;
    if (!n) {
        return { outgoing: [], incoming: [], karis: [], candidates: [] };
    }
    const outgoing = edges.value
        .filter((e) => e.source === n.id)
        .map((e) => ({ edge: e, target: nodeById.value.get(e.target) }))
        .filter((x) => x.target);
    const incoming = edges.value
        .filter((e) => e.target === n.id)
        .map((e) => ({ edge: e, source: nodeById.value.get(e.source) }))
        .filter((x) => x.source);
    return {
        outgoing,
        incoming,
        karis: karisForNode(n.id),
        candidates: candidatesForNode(n.id),
    };
});

function cardDimmed(card) {
    const anchor = anchorNodeId.value;
    if (!anchor) {
        return false;
    }
    const rel = relatedInfo.value.related;
    if (card.mode === 'single_class' && card.cls) {
        const isAnchor = anchor === card.cls.id || anchor === card.fileNode.id || (!card.expanded && card.methods.some((m) => m.id === anchor));
        return !isAnchor && !rel.has(card.cls.id) && !rel.has(card.fileNode.id) && !card.methods.some((m) => m.id === anchor || rel.has(m.id));
    }
    const allIds = [
        card.fileNode.id,
        ...card.classes.flatMap((c) => [c.id, ...methodsForClass(c.id).map((m) => m.id)]),
        ...card.functions.map((fn) => fn.id),
    ];
    return !allIds.some((id) => id === anchor || rel.has(id));
}

function candidateTag(cand) {
    if (cand.overlaps_kari_code) {
        return `重複:${cand.overlaps_kari_code}`;
    }
    if (cand.overlap_reason === 'same_site_duplicate_candidate') {
        return '同行別式';
    }
    return '未リンク候補';
}

function impactOutcomeLabel(outcome) {
    const map = {
        found: '影響可能性あり（CALLS 逆方向到達）',
        not_found_in_observed_graph: '観測グラフ上に呼出元なし',
        undetermined_due_to_partial_source: '未解決参照/部分解析のため判定不能',
        truncated_by_limits: '探索上限により打切り',
        not_applicable: 'グラフ未紐付のため未探索',
        invalid_input: '探索入力不整合のため未探索',
    };
    return map[outcome] ?? outcome;
}
</script>

<template>
    <section class="space-y-3">
        <ProjectHeader
            :project-id="projectId"
            :project="projectData?.data"
            :error-status="projectError?.status"
            current="map"
        />

        <!-- 1. 上部：ヘッダ・表示版セレクタ・サマリー -->
        <header class="space-y-3 rounded-lg border border-slate-200 bg-white p-4">
            <div class="flex flex-wrap items-center gap-3">
                <div class="ml-auto flex flex-wrap items-center gap-2">
                    <label class="flex items-center gap-2 text-xs text-slate-600">
                        <span class="font-semibold">表示版</span>
                        <select
                            :value="selectedImport"
                            class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs text-slate-900"
                            aria-label="表示する取込み版を選択"
                            @change="onImportChange"
                        >
                            <option value="latest">
                                最新（自動追従）{{ imports[0] ? `→ #${imports[0].id} (${imports[0].status})` : '' }}
                            </option>
                            <option
                                v-for="imp in imports"
                                :key="imp.id"
                                :value="String(imp.id)"
                            >
                                過去版指定: #{{ imp.id }} {{ imp.commit_sha ? imp.commit_sha.slice(0, 8) : 'no-sha' }} [{{ imp.status }}]
                            </option>
                        </select>
                    </label>
                    <button
                        type="button"
                        class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        @click="fetchAll({ keepSelection: true })"
                    >
                        最新を再取得
                    </button>
                    <span
                        v-if="apiError"
                        class="rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-bold text-rose-800"
                    >
                        HTTP {{ apiError.status }} エラー
                    </span>
                    <span
                        v-else-if="isProcessing"
                        class="rounded-full border border-blue-200 bg-blue-50 px-2.5 py-0.5 text-xs font-bold text-blue-800"
                    >
                        処理中（自動更新）
                    </span>
                    <span
                        v-else-if="isFailedOrEmpty"
                        class="rounded-full border border-rose-200 bg-rose-50 px-2.5 py-0.5 text-xs font-bold text-rose-800"
                    >
                        {{ analysisStatus }}（旧版非表示）
                    </span>
                    <span
                        v-else-if="mapData"
                        class="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-bold text-emerald-800"
                    >
                        保存済みグラフ直読（再解析なし・G7検証済）
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                    <div class="text-[11px] font-bold text-slate-500">
                        対象版
                    </div>
                    <div class="truncate font-mono text-sm font-bold text-slate-900">
                        {{ mapData?.snapshot?.revision || '—' }}
                    </div>
                    <div class="truncate text-xs text-slate-600">
                        Import #{{ mapData?.snapshot?.import_id ?? '—' }} / GraphRun #{{ mapData?.snapshot?.graph_run_id ?? '—' }}
                    </div>
                </div>

                <div class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2">
                    <div class="text-[11px] font-bold text-slate-500">
                        解析範囲
                    </div>
                    <div class="truncate text-sm font-bold text-slate-900">
                        {{ mapData ? `${mapData.coverage?.scope || 'app/*.php'}（解析 ${(mapData.coverage?.parsed_paths || []).length}）` : '—' }}
                    </div>
                    <div class="truncate text-xs text-slate-600">
                        被覆: {{ mapData?.coverage?.status || '—' }} / 対象外 {{ unsupportedPaths.length }} / 未解決 {{ (mapData?.coverage?.unresolved_references || []).length }}
                    </div>
                </div>

                <button
                    type="button"
                    class="rounded-lg border px-3 py-2 text-left transition hover:shadow-sm"
                    :class="mapData?.karis === null ? 'border-dashed border-slate-400 bg-slate-100' : 'border-orange-300 bg-orange-50'"
                    @click="selection = null"
                >
                    <div class="text-[11px] font-bold text-orange-900">
                        既知KARI件数
                    </div>
                    <div class="text-sm font-bold text-orange-950">
                        {{ !mapData || mapData.karis === null ? '未解析' : `${karis.length}件` }}
                    </div>
                    <div class="truncate text-xs text-orange-900/80">
                        <template v-if="!mapData || mapData.karis === null">
                            {{ isProcessing ? '取込み処理中（0件ではない）' : '未実行・失敗（0件ではない）' }}
                        </template>
                        <template v-else>
                            PHP内 {{ mapData.counts?.known_kari_in_scope ?? 0 }}件 / 対象外 {{ mapData.counts?.known_kari_out_of_scope ?? 0 }}件
                        </template>
                    </div>
                </button>

                <button
                    type="button"
                    class="rounded-lg border px-3 py-2 text-left transition hover:shadow-sm"
                    :class="mapData?.candidates === null ? 'border-dashed border-slate-400 bg-slate-100' : 'border-violet-300 bg-violet-50'"
                    @click="selection = null"
                >
                    <div class="text-[11px] font-bold text-violet-900">
                        G7検証済み 未確認候補
                    </div>
                    <div class="text-sm font-bold text-violet-950">
                        {{ !mapData || mapData.candidates === null ? '未解析' : `未リンク ${mapData.counts?.candidate_new_count ?? 0}件` }}
                    </div>
                    <div class="truncate text-xs text-violet-900/80">
                        <template v-if="!mapData || mapData.candidates === null">
                            {{ isProcessing ? '取込み処理中（0件ではない）' : 'G3 未実行（0件ではない）' }}
                        </template>
                        <template v-else>
                            検証済 {{ mapData.counts?.candidate_total ?? 0 }}出現 / 重複 {{ mapData.counts?.candidate_overlap_count ?? 0 }} / 同行別式 {{ mapData.counts?.candidate_duplicate_count ?? 0 }}（未リンク≠仮置き確定）
                        </template>
                    </div>
                </button>
            </div>

            <div
                v-if="mapData?.role_classifier_meta"
                class="flex flex-wrap items-center justify-between gap-2 rounded border border-indigo-200 bg-indigo-50/70 px-3 py-1.5 text-xs text-indigo-950"
            >
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold">役割推定・参考事例</span>
                    <span>人の事例: {{ mapData.role_classifier_meta.human_training_count }}件</span>
                    <span>人工教師（オプトイン）: {{ mapData.role_classifier_meta.include_pretrained ? `${mapData.role_classifier_meta.synthetic_training_count}件有効` : 'OFF' }}</span>
                </div>
                <button
                    type="button"
                    class="rounded border px-2.5 py-0.5 text-[11px] font-semibold transition"
                    :class="includePretrained ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-indigo-300 bg-white text-indigo-900 hover:bg-indigo-100'"
                    @click="togglePretrained"
                >
                    人工初期教師データ: {{ includePretrained ? 'ON' : 'OFF' }}
                </button>
            </div>

            <div
                v-if="isShowingPast"
                class="flex flex-wrap items-center justify-between gap-2 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900"
                role="note"
            >
                <span><strong>過去版を明示表示中：</strong>現在は過去の取込み版（Import #{{ mapData?.snapshot?.import_id }}）を表示しています。</span>
                <button
                    type="button"
                    class="rounded border border-amber-400 bg-white px-2.5 py-0.5 font-semibold text-amber-900 hover:bg-amber-100"
                    @click="backToLatest"
                >
                    最新へ戻る
                </button>
            </div>

            <div
                v-if="apiError"
                class="rounded border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-900"
                role="alert"
            >
                API エラー (HTTP {{ apiError.status }}): {{ apiError.message }}
            </div>
            <div
                v-else-if="isProcessing"
                class="rounded border border-blue-300 bg-blue-50 px-3 py-2 text-xs font-semibold text-blue-900"
                role="status"
            >
                処理中：{{ mapData?.error_message || '完了後に最新マップを自動取得します。' }}
            </div>
            <div
                v-else-if="isFailedOrEmpty"
                class="rounded border border-rose-300 bg-rose-50 px-3 py-2 text-xs font-semibold text-rose-900"
                role="alert"
            >
                {{ mapData?.error_message || '構造グラフを表示できません。旧版を最新版として表示しません。' }}
            </div>
        </header>

        <!-- 2カラム：中央SVG + 右側詳細パネル -->
        <div class="grid min-h-[620px] overflow-hidden rounded-lg border border-slate-200 bg-white lg:grid-cols-[minmax(0,1fr)_360px]">
            <!-- 中央 SVG キャンバス -->
            <div class="flex min-w-0 flex-col border-b border-slate-200 lg:border-r lg:border-b-0">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-slate-50 px-3 py-2">
                    <div
                        class="inline-flex rounded-md border border-slate-200 bg-slate-200/70 p-0.5 text-xs"
                        role="group"
                        aria-label="表示する関係の切替"
                    >
                        <button
                            v-for="mode in [
                                { key: 'CALLS', label: '呼び出し関係 (CALLS)' },
                                { key: 'CONTAINS', label: '包含関係 (CONTAINS)' },
                                { key: 'BOTH', label: '両方表示' },
                            ]"
                            :key="mode.key"
                            type="button"
                            class="rounded px-2.5 py-1 font-semibold transition"
                            :class="relationMode === mode.key ? 'bg-slate-900 text-white' : 'text-slate-600 hover:text-slate-900'"
                            @click="relationMode = mode.key"
                        >
                            {{ mode.label }}
                        </button>
                    </div>
                    <div class="flex flex-wrap gap-1.5 text-xs">
                        <button
                            type="button"
                            class="rounded border border-slate-300 bg-white px-2.5 py-1 font-semibold text-slate-700 hover:bg-slate-50"
                            @click="expandAllClasses"
                        >
                            すべて展開
                        </button>
                        <button
                            type="button"
                            class="rounded border border-slate-300 bg-white px-2.5 py-1 font-semibold text-slate-700 hover:bg-slate-50"
                            @click="collapseAllClasses"
                        >
                            すべて折畳
                        </button>
                        <button
                            type="button"
                            class="rounded border border-slate-300 bg-white px-2.5 py-1 font-semibold text-slate-700 hover:bg-slate-50"
                            @click="resetView"
                        >
                            選択解除
                        </button>
                        <button
                            type="button"
                            class="rounded border border-blue-300 bg-blue-50 px-2.5 py-1 font-semibold text-blue-800 hover:bg-blue-100"
                            :disabled="analysisStatus !== 'succeeded'"
                            @click="showG5Modal = true"
                        >
                            graphLayout.mjs 比較
                        </button>
                    </div>
                </div>

                <div
                    ref="canvasRef"
                    class="relative flex min-h-[460px] flex-1 items-start justify-center-safe overflow-auto bg-slate-50 p-3"
                    style="background-image: radial-gradient(#cbd5e1 0.8px, transparent 0.8px); background-size: 18px 18px;"
                >
                    <p
                        v-if="loading && !mapData"
                        class="text-sm text-slate-500"
                    >
                        構造マップを読み込んでいます…
                    </p>
                    <div
                        v-else-if="apiError"
                        class="max-w-lg rounded-xl border-2 border-rose-500 bg-white p-5 shadow-sm"
                        role="alert"
                    >
                        <h2 class="text-base font-bold text-rose-800">
                            HTTP {{ apiError.status }} — 構造マップを表示できません
                        </h2>
                        <p class="mt-2 text-xs leading-relaxed text-slate-700">
                            {{ apiError.message }}
                        </p>
                    </div>
                    <div
                        v-else-if="isProcessing"
                        class="max-w-lg rounded-xl border-2 border-blue-500 bg-white p-5 shadow-sm"
                        role="status"
                    >
                        <h2 class="text-base font-bold text-blue-800">
                            取込み処理中（processing）— 旧版は表示しません
                        </h2>
                        <p class="mt-2 text-xs leading-relaxed text-slate-700">
                            {{ mapData?.error_message || '完了後に最新マップを自動取得します。' }}
                        </p>
                    </div>
                    <div
                        v-else-if="isFailedOrEmpty"
                        class="max-w-lg rounded-xl border-2 border-rose-500 bg-white p-5 shadow-sm"
                        role="alert"
                    >
                        <h2 class="text-base font-bold text-rose-800">
                            {{ analysisStatus === 'not_imported' ? 'まだ取込みが実行されていません' : '旧版を最新版として表示しません（fail-closed）' }}
                        </h2>
                        <p class="mt-2 text-xs leading-relaxed text-slate-700">
                            {{ mapData?.error_message }}
                        </p>
                        <pre
                            v-if="mapData?.coverage?.diagnostics?.length"
                            class="mt-3 overflow-auto rounded border border-rose-200 bg-rose-50 p-2 font-mono text-[11px] text-rose-900"
                        >{{ mapData.coverage.diagnostics.join('\n') }}</pre>
                    </div>

                    <!-- CONTAINS ツリー -->
                    <svg
                        v-else-if="relationMode === 'CONTAINS'"
                        class="h-full max-h-[640px] w-full"
                        :viewBox="`0 0 ${containsLayout.width} ${containsLayout.height}`"
                        preserveAspectRatio="xMidYMid meet"
                        role="img"
                        aria-label="包含関係ツリー"
                        @click="selection = null"
                    >
                        <defs>
                            <marker
                                id="smap-arrow-contains"
                                markerWidth="9"
                                markerHeight="9"
                                refX="8"
                                refY="4"
                                orient="auto"
                                markerUnits="userSpaceOnUse"
                            >
                                <path
                                    d="M 0 0 L 8.5 4 L 0 8 z"
                                    :fill="COLORS.edgeContains"
                                />
                            </marker>
                            <marker
                                id="smap-arrow-related"
                                markerWidth="9"
                                markerHeight="9"
                                refX="8"
                                refY="4"
                                orient="auto"
                                markerUnits="userSpaceOnUse"
                            >
                                <path
                                    d="M 0 0 L 8.5 4 L 0 8 z"
                                    :fill="COLORS.edgeRelated"
                                />
                            </marker>
                        </defs>
                        <path
                            v-for="e in containsLayout.edges"
                            :key="e.id"
                            :d="e.pathD"
                            fill="none"
                            :stroke="e.isRel ? COLORS.edgeRelated : COLORS.edgeContains"
                            :stroke-width="e.isRel ? 2.4 : 1.5"
                            :marker-end="e.isRel ? 'url(#smap-arrow-related)' : 'url(#smap-arrow-contains)'"
                            :opacity="anchorNodeId && !e.isRel ? 0.45 : 1"
                        />
                        <g
                            v-for="it in containsLayout.items"
                            :key="it.node.id"
                            :data-node-id="it.node.id"
                            :transform="`translate(${it.x}, ${it.y})`"
                            :opacity="anchorNodeId && anchorNodeId !== it.node.id && !relatedInfo.related.has(it.node.id) ? 0.55 : 1"
                            class="cursor-pointer"
                            @click.stop="selection = { kind: 'node', id: it.node.id }"
                        >
                            <rect
                                :width="it.w"
                                :height="it.h"
                                rx="8"
                                :fill="cardStyle(it.node.id, it.node.type === 'CLASS').fill"
                                :stroke="anchorNodeId === it.node.id ? COLORS.selectedRing : cardStyle(it.node.id, it.node.type === 'CLASS').stroke"
                                :stroke-width="anchorNodeId === it.node.id ? 2.5 : 1.5"
                            />
                            <text
                                x="10"
                                y="19"
                                font-size="11.5"
                                font-weight="700"
                                :fill="cardStyle(it.node.id, it.node.type === 'CLASS').text"
                                font-family="ui-monospace, Consolas, monospace"
                            >
                                {{ truncate(it.node.displayName, 26) }}
                            </text>
                            <text
                                x="10"
                                y="34"
                                font-size="10"
                                fill="#64748b"
                                font-family="ui-monospace, Consolas, monospace"
                            >
                                {{ it.node.type }} · L{{ it.node.start_line }}–{{ it.node.end_line }}
                            </text>
                        </g>
                    </svg>

                    <!-- CALLS / BOTH 全体グラフ -->
                    <svg
                        v-else
                        class="block w-full min-w-[680px]"
                        :style="{ height: `${Math.max(460, callLayout.height)}px` }"
                        :viewBox="`0 0 ${callLayout.width} ${callLayout.height}`"
                        preserveAspectRatio="xMidYMin meet"
                        role="img"
                        aria-label="ファイル・クラス・関数単位のコード構造グラフ"
                        @click="selection = null"
                    >
                        <defs>
                            <marker
                                id="smap-call-confirmed"
                                markerWidth="9"
                                markerHeight="9"
                                refX="8"
                                refY="4"
                                orient="auto"
                                markerUnits="userSpaceOnUse"
                            >
                                <path
                                    d="M 0 0 L 8.5 4 L 0 8 z"
                                    :fill="COLORS.edgeConfirmed"
                                />
                            </marker>
                            <marker
                                id="smap-call-candidate"
                                markerWidth="9"
                                markerHeight="9"
                                refX="8"
                                refY="4"
                                orient="auto"
                                markerUnits="userSpaceOnUse"
                            >
                                <path
                                    d="M 0 0 L 8.5 4 L 0 8 z"
                                    :fill="COLORS.edgeCandidate"
                                />
                            </marker>
                            <marker
                                id="smap-call-related"
                                markerWidth="9"
                                markerHeight="9"
                                refX="8"
                                refY="4"
                                orient="auto"
                                markerUnits="userSpaceOnUse"
                            >
                                <path
                                    d="M 0 0 L 8.5 4 L 0 8 z"
                                    :fill="COLORS.edgeRelated"
                                />
                            </marker>
                        </defs>

                        <!-- 辺 -->
                        <g>
                            <path
                                v-for="e in callLayout.callEdges"
                                :key="e.key"
                                :d="e.pathD"
                                fill="none"
                                :stroke="e.isRel ? COLORS.edgeRelated : (e.status === 'candidate' ? COLORS.edgeCandidate : COLORS.edgeConfirmed)"
                                :stroke-width="e.isRel ? 2.6 : 1.8"
                                :stroke-dasharray="e.status === 'candidate' ? '7 5' : undefined"
                                :marker-end="e.isRel ? 'url(#smap-call-related)' : (e.status === 'candidate' ? 'url(#smap-call-candidate)' : 'url(#smap-call-confirmed)')"
                                :opacity="anchorNodeId && !e.isRel ? 0.45 : 1"
                            />
                        </g>

                        <!-- ファイル／クラス／関数カード -->
                        <g
                            v-for="card in callLayout.cards"
                            :key="card.fileNode.id"
                            :data-node-id="card.mode === 'single_class' && card.cls ? card.cls.id : card.fileNode.id"
                            :transform="`translate(${card.x}, ${card.y})`"
                            :opacity="cardDimmed(card) ? 0.6 : 1"
                            class="cursor-pointer"
                            @click.stop="card.mode === 'single_class' && card.cls ? toggleClass(card.cls.id) : (selection = { kind: 'node', id: card.fileNode.id })"
                        >
                            <template v-if="card.mode === 'single_class' && card.cls">
                                <rect
                                    v-if="selection?.kind === 'node' && (selection.id === card.cls.id || selection.id === card.fileNode.id)"
                                    x="-4"
                                    y="-4"
                                    :width="card.width + 8"
                                    :height="card.height + 8"
                                    rx="14"
                                    fill="none"
                                    :stroke="COLORS.selectedRing"
                                    stroke-width="2.5"
                                />
                                <rect
                                    :width="card.width"
                                    :height="card.height"
                                    rx="11"
                                    :fill="cardStyle(card.cls.id, true).fill"
                                    :stroke="cardStyle(card.cls.id, true).stroke"
                                    :stroke-width="cardStyle(card.cls.id, true).tone !== 'normal' ? 2 : 1.5"
                                />
                                <path
                                    :d="headerPath(card.width, card.height, card.headerH, card.expanded)"
                                    :fill="cardStyle(card.cls.id, true).header"
                                />
                                <text
                                    x="14"
                                    y="20"
                                    font-size="10.5"
                                    fill="#475569"
                                    font-family="ui-monospace, Consolas, monospace"
                                >
                                    {{ truncate(card.fileNode.path, 32) }}
                                </text>
                                <text
                                    x="14"
                                    y="42"
                                    font-size="15"
                                    font-weight="700"
                                    :fill="cardStyle(card.cls.id, true).text"
                                >
                                    {{ card.cls.displayName }}
                                </text>
                                <text
                                    :x="card.width - 14"
                                    y="42"
                                    text-anchor="end"
                                    font-size="10"
                                    fill="#64748b"
                                    font-family="ui-monospace, Consolas, monospace"
                                >
                                    L{{ card.fileNode.start_line }}–{{ card.fileNode.end_line }}
                                </text>

                                <g :transform="`translate(${card.width - 96}, 10)`">
                                    <rect
                                        width="84"
                                        height="22"
                                        rx="11"
                                        fill="#fff"
                                        stroke="#cbd5e1"
                                    />
                                    <text
                                        x="42"
                                        y="14.5"
                                        text-anchor="middle"
                                        font-size="10"
                                        font-weight="700"
                                        fill="#334155"
                                    >
                                        {{ card.expanded ? '▼ 折畳' : `▶ ${card.methods.length} method` }}
                                    </text>
                                </g>

                                <g v-if="karisInClassTree(card.cls.id).length > 0">
                                    <rect
                                        x="14"
                                        y="49"
                                        width="78"
                                        height="18"
                                        rx="9"
                                        :fill="COLORS.kari.badge"
                                    />
                                    <text
                                        x="53"
                                        y="61.5"
                                        text-anchor="middle"
                                        font-size="10"
                                        font-weight="700"
                                        fill="#fff"
                                    >
                                        KARI {{ karisInClassTree(card.cls.id).length }}件
                                    </text>
                                </g>
                                <g v-if="candidatesInClassTree(card.cls.id).length > 0">
                                    <rect
                                        :x="karisInClassTree(card.cls.id).length > 0 ? 98 : 14"
                                        y="49"
                                        width="96"
                                        height="18"
                                        rx="9"
                                        :fill="COLORS.cand.badge"
                                    />
                                    <text
                                        :x="karisInClassTree(card.cls.id).length > 0 ? 146 : 62"
                                        y="61.5"
                                        text-anchor="middle"
                                        font-size="10"
                                        font-weight="700"
                                        fill="#fff"
                                    >
                                        G7候補 {{ candidatesInClassTree(card.cls.id).length }}出現
                                    </text>
                                </g>
                                <text
                                    v-if="karisInClassTree(card.cls.id).length === 0 && candidatesInClassTree(card.cls.id).length === 0"
                                    x="14"
                                    y="62"
                                    font-size="10.5"
                                    fill="#64748b"
                                >
                                    目印・未確認候補なし（通常）
                                </text>

                                <!-- 展開時: クラス定数 KARI -->
                                <g
                                    v-if="card.directKariBox"
                                    :transform="`translate(12, ${card.directKariBox.y})`"
                                >
                                    <rect
                                        :width="card.width - 24"
                                        :height="card.directKariBox.h"
                                        rx="7"
                                        fill="#fff7ed"
                                        stroke="#fdba74"
                                        stroke-dasharray="4 3"
                                    />
                                    <text
                                        x="9"
                                        y="15"
                                        font-size="10"
                                        font-weight="700"
                                        fill="#9a3412"
                                    >
                                        クラス定数 KARI（enclosing_fallback）
                                    </text>
                                    <g
                                        v-for="(k, ki) in card.directKariBox.items"
                                        :key="k.location_id"
                                        :transform="`translate(8, ${22 + ki * 24})`"
                                        class="cursor-pointer"
                                        @click.stop="selectKari(k)"
                                    >
                                        <rect
                                            :width="card.width - 40"
                                            height="20"
                                            rx="5"
                                            :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#ea580c' : '#ffedd5'"
                                            :stroke="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#0f172a' : '#fdba74'"
                                            :stroke-width="selection?.kind === 'kari' && selection.id === String(k.location_id) ? 1.8 : 1"
                                        />
                                        <text
                                            x="8"
                                            y="13.5"
                                            font-size="10"
                                            font-weight="700"
                                            :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#fff' : '#9a3412'"
                                            font-family="ui-monospace, Consolas, monospace"
                                        >
                                            {{ truncate(`${k.code} L${k.line}: ${k.snippet.replace(/^public const\s+/, '').replace(/;$/, '')}`, 44) }}
                                        </text>
                                    </g>
                                </g>

                                <!-- 展開時: メソッド -->
                                <g
                                    v-for="me in card.methodEntries"
                                    :key="me.node.id"
                                    :data-node-id="me.node.id"
                                    :transform="`translate(${me.localX}, ${me.localY})`"
                                    class="cursor-pointer"
                                    @click.stop="selection = { kind: 'node', id: me.node.id }"
                                >
                                    <rect
                                        :width="me.w"
                                        :height="me.h"
                                        rx="8"
                                        :fill="cardStyle(me.node.id, false).fill"
                                        :stroke="selection?.kind === 'node' && selection.id === me.node.id ? COLORS.selectedRing : cardStyle(me.node.id, false).stroke"
                                        :stroke-width="selection?.kind === 'node' && selection.id === me.node.id ? 2.4 : 1.5"
                                    />
                                    <text
                                        x="10"
                                        y="18"
                                        font-size="12.5"
                                        font-weight="700"
                                        :fill="cardStyle(me.node.id, false).text"
                                        font-family="ui-monospace, Consolas, monospace"
                                    >
                                        {{ me.node.displayName }}
                                    </text>
                                    <text
                                        :x="me.w - 10"
                                        y="18"
                                        text-anchor="end"
                                        font-size="10"
                                        fill="#64748b"
                                        font-family="ui-monospace, Consolas, monospace"
                                    >
                                        L{{ me.node.start_line }}–{{ me.node.end_line }}
                                    </text>
                                    <text
                                        x="10"
                                        y="34"
                                        font-size="10"
                                        fill="#64748b"
                                    >
                                        METHOD · {{ me.karis.length ? `KARI ${me.karis.length}` : (me.candidates.length ? `G7候補 ${me.candidates.length}出現` : '通常') }}
                                    </text>

                                    <g
                                        v-for="(k, ki) in me.karis"
                                        :key="k.location_id"
                                        :transform="`translate(${10 + ki * 66}, 40)`"
                                        @click.stop="selectKari(k)"
                                    >
                                        <rect
                                            width="60"
                                            height="18"
                                            rx="9"
                                            :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#ea580c' : '#ffedd5'"
                                            :stroke="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#0f172a' : '#ea580c'"
                                        />
                                        <text
                                            x="30"
                                            y="12.5"
                                            text-anchor="middle"
                                            font-size="10"
                                            font-weight="700"
                                            :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#fff' : '#9a3412'"
                                        >
                                            {{ k.code }}
                                        </text>
                                    </g>

                                    <g
                                        v-for="(cand, ci) in me.candidates"
                                        :key="cand.id"
                                        :transform="`translate(8, ${(me.karis.length ? 62 : 40) + ci * 24})`"
                                        @click.stop="selectCandidate(cand)"
                                    >
                                        <rect
                                            :width="me.w - 16"
                                            height="20"
                                            rx="5"
                                            :fill="selection?.kind === 'candidate' && selection.id === cand.id ? '#7c3aed' : '#ede9fe'"
                                            :stroke="selection?.kind === 'candidate' && selection.id === cand.id ? '#0f172a' : '#7c3aed'"
                                            :stroke-dasharray="selection?.kind === 'candidate' && selection.id === cand.id ? undefined : '4 2'"
                                        />
                                        <text
                                            x="8"
                                            y="13.5"
                                            font-size="9.4"
                                            font-weight="700"
                                            :fill="selection?.kind === 'candidate' && selection.id === cand.id ? '#fff' : (cand.counts_as_new ? '#5b21b6' : '#475569')"
                                            font-family="ui-monospace, Consolas, monospace"
                                        >
                                            {{ truncate(`L${cand.start_line} ${cand.constant_name} ${cand.operator} @${cand.start_offset} [${candidateTag(cand)}]`, 50) }}
                                        </text>
                                    </g>
                                </g>
                            </template>

                            <!-- 複数クラス / トップレベル関数を含むファイル / 関数のみのファイル -->
                            <template v-else>
                                <rect
                                    v-if="selection?.kind === 'node' && selection.id === card.fileNode.id"
                                    x="-4"
                                    y="-4"
                                    :width="card.width + 8"
                                    :height="card.height + 8"
                                    rx="14"
                                    fill="none"
                                    :stroke="COLORS.selectedRing"
                                    stroke-width="2.5"
                                />
                                <rect
                                    :width="card.width"
                                    :height="card.height"
                                    rx="11"
                                    :fill="fileCardStyle(card.fileNode.id).fill"
                                    :stroke="fileCardStyle(card.fileNode.id).stroke"
                                    :stroke-width="fileCardStyle(card.fileNode.id).tone !== 'normal' ? 2 : 1.5"
                                />
                                <path
                                    :d="headerPath(card.width, card.height, card.headerH, card.expanded)"
                                    :fill="fileCardStyle(card.fileNode.id).header"
                                />
                                <text
                                    x="14"
                                    y="20"
                                    font-size="10.5"
                                    fill="#475569"
                                    font-family="ui-monospace, Consolas, monospace"
                                >
                                    {{ truncate(card.fileNode.path, 38) }}
                                </text>
                                <text
                                    x="14"
                                    y="42"
                                    font-size="14"
                                    font-weight="700"
                                    :fill="fileCardStyle(card.fileNode.id).text"
                                >
                                    {{ truncate(card.fileNode.displayName, 26) }}
                                </text>
                                <text
                                    :x="card.width - 14"
                                    y="42"
                                    text-anchor="end"
                                    font-size="10"
                                    fill="#64748b"
                                    font-family="ui-monospace, Consolas, monospace"
                                >
                                    L{{ card.fileNode.start_line }}–{{ card.fileNode.end_line }}
                                </text>
                                <text
                                    x="14"
                                    y="62"
                                    font-size="10.5"
                                    fill="#475569"
                                >
                                    FILE · {{ card.classes.length }} class / {{ card.functions.length }} function
                                </text>

                                <!-- ファイル内クラス（複数クラス対応・個別に折畳/展開） -->
                                <g
                                    v-for="blk in card.classBlocks"
                                    :key="blk.cls.id"
                                    :data-node-id="blk.cls.id"
                                    :transform="`translate(${blk.localX}, ${blk.localY})`"
                                    class="cursor-pointer"
                                    @click.stop="toggleClass(blk.cls.id)"
                                >
                                    <rect
                                        :width="blk.w"
                                        :height="blk.h"
                                        rx="8"
                                        :fill="cardStyle(blk.cls.id, true).fill"
                                        :stroke="selection?.kind === 'node' && selection.id === blk.cls.id ? COLORS.selectedRing : cardStyle(blk.cls.id, true).stroke"
                                        :stroke-width="selection?.kind === 'node' && selection.id === blk.cls.id ? 2.4 : 1.5"
                                    />
                                    <text
                                        x="10"
                                        y="19"
                                        font-size="12.5"
                                        font-weight="700"
                                        :fill="cardStyle(blk.cls.id, true).text"
                                    >
                                        {{ truncate(blk.cls.displayName, 26) }}
                                    </text>
                                    <text
                                        x="10"
                                        y="35"
                                        font-size="10"
                                        fill="#64748b"
                                        font-family="ui-monospace, Consolas, monospace"
                                    >
                                        CLASS · L{{ blk.cls.start_line }}–{{ blk.cls.end_line }}
                                    </text>
                                    <g :transform="`translate(${blk.w - 88}, 10)`">
                                        <rect
                                            width="80"
                                            height="22"
                                            rx="11"
                                            fill="#fff"
                                            stroke="#cbd5e1"
                                        />
                                        <text
                                            x="40"
                                            y="14.5"
                                            text-anchor="middle"
                                            font-size="9.5"
                                            font-weight="700"
                                            fill="#334155"
                                        >
                                            {{ blk.expanded ? '▼ 折畳' : `▶ ${blk.methods.length} method` }}
                                        </text>
                                    </g>

                                    <g
                                        v-if="blk.directKariBox"
                                        :transform="`translate(8, ${blk.directKariBox.y - blk.localY})`"
                                    >
                                        <rect
                                            :width="blk.w - 16"
                                            :height="blk.directKariBox.h"
                                            rx="6"
                                            fill="#fff7ed"
                                            stroke="#fdba74"
                                            stroke-dasharray="4 3"
                                        />
                                        <text
                                            x="8"
                                            y="15"
                                            font-size="9.5"
                                            font-weight="700"
                                            fill="#9a3412"
                                        >
                                            クラス定数 KARI
                                        </text>
                                        <g
                                            v-for="(k, ki) in blk.directKariBox.items"
                                            :key="k.location_id"
                                            :transform="`translate(6, ${22 + ki * 24})`"
                                            @click.stop="selectKari(k)"
                                        >
                                            <rect
                                                :width="blk.w - 28"
                                                height="20"
                                                rx="5"
                                                :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#ea580c' : '#ffedd5'"
                                                :stroke="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#0f172a' : '#fdba74'"
                                            />
                                            <text
                                                x="8"
                                                y="13.5"
                                                font-size="9.5"
                                                font-weight="700"
                                                :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#fff' : '#9a3412'"
                                                font-family="ui-monospace, Consolas, monospace"
                                            >
                                                {{ truncate(`${k.code} L${k.line} (#${k.location_id})`, 36) }}
                                            </text>
                                        </g>
                                    </g>

                                    <g
                                        v-for="me in blk.methodEntries"
                                        :key="me.node.id"
                                        :data-node-id="me.node.id"
                                        :transform="`translate(${me.localX - blk.localX}, ${me.localY - blk.localY})`"
                                        class="cursor-pointer"
                                        @click.stop="selection = { kind: 'node', id: me.node.id }"
                                    >
                                        <rect
                                            :width="me.w"
                                            :height="me.h"
                                            rx="7"
                                            :fill="cardStyle(me.node.id, false).fill"
                                            :stroke="selection?.kind === 'node' && selection.id === me.node.id ? COLORS.selectedRing : cardStyle(me.node.id, false).stroke"
                                            :stroke-width="selection?.kind === 'node' && selection.id === me.node.id ? 2.2 : 1.3"
                                        />
                                        <text
                                            x="10"
                                            y="18"
                                            font-size="11.5"
                                            font-weight="700"
                                            :fill="cardStyle(me.node.id, false).text"
                                            font-family="ui-monospace, Consolas, monospace"
                                        >
                                            {{ truncate(me.node.displayName, 26) }}
                                        </text>
                                        <text
                                            :x="me.w - 10"
                                            y="18"
                                            text-anchor="end"
                                            font-size="9.5"
                                            fill="#64748b"
                                            font-family="ui-monospace, Consolas, monospace"
                                        >
                                            L{{ me.node.start_line }}–{{ me.node.end_line }}
                                        </text>
                                        <text
                                            x="10"
                                            y="34"
                                            font-size="9.5"
                                            fill="#64748b"
                                        >
                                            METHOD · {{ me.karis.length ? `KARI ${me.karis.length}` : (me.candidates.length ? `G7候補 ${me.candidates.length}出現` : '通常') }}
                                        </text>
                                        <g
                                            v-for="(k, ki) in me.karis"
                                            :key="k.location_id"
                                            :transform="`translate(${10 + ki * 66}, 40)`"
                                            @click.stop="selectKari(k)"
                                        >
                                            <rect
                                                width="60"
                                                height="18"
                                                rx="9"
                                                :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#ea580c' : '#ffedd5'"
                                                :stroke="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#0f172a' : '#ea580c'"
                                            />
                                            <text
                                                x="30"
                                                y="12.5"
                                                text-anchor="middle"
                                                font-size="9.5"
                                                font-weight="700"
                                                :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#fff' : '#9a3412'"
                                            >
                                                {{ k.code }}
                                            </text>
                                        </g>
                                        <g
                                            v-for="(cand, ci) in me.candidates"
                                            :key="cand.id"
                                            :transform="`translate(8, ${(me.karis.length ? 62 : 40) + ci * 24})`"
                                            @click.stop="selectCandidate(cand)"
                                        >
                                            <rect
                                                :width="me.w - 16"
                                                height="20"
                                                rx="5"
                                                :fill="selection?.kind === 'candidate' && selection.id === cand.id ? '#7c3aed' : '#ede9fe'"
                                                :stroke="selection?.kind === 'candidate' && selection.id === cand.id ? '#0f172a' : '#7c3aed'"
                                            />
                                            <text
                                                x="8"
                                                y="13.5"
                                                font-size="9"
                                                font-weight="700"
                                                :fill="selection?.kind === 'candidate' && selection.id === cand.id ? '#fff' : '#5b21b6'"
                                                font-family="ui-monospace, Consolas, monospace"
                                            >
                                                {{ truncate(`L${cand.start_line} ${cand.constant_name} ${cand.operator} [${candidateTag(cand)}]`, 44) }}
                                            </text>
                                        </g>
                                    </g>
                                </g>

                                <!-- ファイル直下トップレベル関数 -->
                                <g
                                    v-for="fe in card.functionEntries"
                                    :key="fe.node.id"
                                    :data-node-id="fe.node.id"
                                    :transform="`translate(${fe.localX}, ${fe.localY})`"
                                    class="cursor-pointer"
                                    @click.stop="selection = { kind: 'node', id: fe.node.id }"
                                >
                                    <rect
                                        :width="fe.w"
                                        :height="fe.h"
                                        rx="8"
                                        :fill="cardStyle(fe.node.id, false).fill"
                                        :stroke="selection?.kind === 'node' && selection.id === fe.node.id ? COLORS.selectedRing : cardStyle(fe.node.id, false).stroke"
                                        :stroke-width="selection?.kind === 'node' && selection.id === fe.node.id ? 2.4 : 1.5"
                                    />
                                    <text
                                        x="10"
                                        y="18"
                                        font-size="12"
                                        font-weight="700"
                                        :fill="cardStyle(fe.node.id, false).text"
                                        font-family="ui-monospace, Consolas, monospace"
                                    >
                                        {{ truncate(fe.node.displayName, 26) }}
                                    </text>
                                    <text
                                        :x="fe.w - 10"
                                        y="18"
                                        text-anchor="end"
                                        font-size="10"
                                        fill="#64748b"
                                        font-family="ui-monospace, Consolas, monospace"
                                    >
                                        L{{ fe.node.start_line }}–{{ fe.node.end_line }}
                                    </text>
                                    <text
                                        x="10"
                                        y="34"
                                        font-size="10"
                                        fill="#64748b"
                                    >
                                        FUNCTION · {{ fe.karis.length ? `KARI ${fe.karis.length}` : (fe.candidates.length ? `G7候補 ${fe.candidates.length}出現` : '通常') }}
                                    </text>
                                    <g
                                        v-for="(k, ki) in fe.karis"
                                        :key="k.location_id"
                                        :transform="`translate(${10 + ki * 66}, 40)`"
                                        @click.stop="selectKari(k)"
                                    >
                                        <rect
                                            width="60"
                                            height="18"
                                            rx="9"
                                            :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#ea580c' : '#ffedd5'"
                                            :stroke="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#0f172a' : '#ea580c'"
                                        />
                                        <text
                                            x="30"
                                            y="12.5"
                                            text-anchor="middle"
                                            font-size="10"
                                            font-weight="700"
                                            :fill="selection?.kind === 'kari' && selection.id === String(k.location_id) ? '#fff' : '#9a3412'"
                                        >
                                            {{ k.code }}
                                        </text>
                                    </g>
                                </g>
                            </template>
                        </g>

                        <!-- 辺ラベル -->
                        <g
                            v-for="e in callLayout.callEdges"
                            :key="`${e.key}-label`"
                            :transform="`translate(${e.labelX - e.labelW / 2}, ${e.labelY - 9})`"
                            :opacity="anchorNodeId && !e.isRel ? 0.45 : 1"
                        >
                            <rect
                                :width="e.labelW"
                                height="18"
                                rx="9"
                                :fill="e.isRel ? '#eff6ff' : '#fff'"
                                :stroke="e.isRel ? COLORS.edgeRelated : (e.status === 'candidate' ? COLORS.edgeCandidate : COLORS.edgeConfirmed)"
                            />
                            <text
                                :x="e.labelW / 2"
                                y="12.5"
                                text-anchor="middle"
                                font-size="10"
                                font-weight="700"
                                :fill="e.isRel ? COLORS.related.text : '#334155'"
                                font-family="ui-monospace, Consolas, monospace"
                            >
                                {{ e.label }}
                            </text>
                        </g>
                    </svg>
                </div>

                <!-- 解析対象外ストリップ -->
                <div
                    v-if="unsupportedPaths.length"
                    class="flex flex-wrap items-center gap-2 border-t border-slate-200 bg-white px-3 py-2 text-xs"
                >
                    <span class="font-bold text-slate-600">解析対象外 (out_of_scope):</span>
                    <button
                        v-for="u in unsupportedPaths"
                        :key="u.path"
                        type="button"
                        class="rounded border px-2 py-0.5 font-mono text-[11px]"
                        :class="karis.some((k) => k.file === u.path) ? 'border-orange-300 bg-orange-50 text-orange-900' : 'border-slate-300 bg-slate-50 text-slate-700'"
                        @click="() => {
                            const hit = karis.find((k) => k.file === u.path);
                            selection = hit ? { kind: 'kari', id: String(hit.location_id) } : { kind: 'oos', id: u.path };
                        }"
                    >
                        {{ u.path }}<template v-if="karis.find((k) => k.file === u.path)">
                            · {{ karis.find((k) => k.file === u.path).code }}
                        </template>
                    </button>
                </div>

                <!-- 凡例 -->
                <footer class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 bg-white px-3 py-2 text-[11px] text-slate-600">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="inline-flex items-center gap-1"><i class="inline-block size-2.5 rounded-sm border border-orange-600 bg-orange-50" />既知KARI（橙）</span>
                        <span class="inline-flex items-center gap-1"><i class="inline-block size-2.5 rounded-sm border border-violet-600 bg-violet-50" />G7検証済み候補（紫）</span>
                        <span class="inline-flex items-center gap-1"><i class="inline-block size-2.5 rounded-sm border border-blue-600 bg-blue-50" />選択関連（青）</span>
                        <span class="inline-flex items-center gap-1"><i class="inline-block size-2.5 rounded-sm border border-slate-500 bg-white" />通常（灰）</span>
                        <span class="inline-flex items-center gap-1"><i class="inline-block w-5 border-t-2 border-slate-600" />確定辺（confirmed）</span>
                        <span class="inline-flex items-center gap-1"><i class="inline-block w-5 border-t-2 border-dashed border-violet-600" />候補辺（candidate）</span>
                    </div>
                    <span class="text-slate-400">既存部分グラフ API (/api/karis/{kari}/graph) は維持</span>
                </footer>
            </div>

            <!-- 右側インスペクタ -->
            <aside
                class="flex min-h-0 flex-col overflow-y-auto bg-white p-4 text-xs"
                aria-label="選択箇所の詳細パネル"
            >
                <template v-if="selectedCandidate">
                    <div class="space-y-1.5 border-b border-slate-200 pb-3">
                        <div class="flex flex-wrap gap-1.5">
                            <span class="rounded border border-violet-300 bg-violet-50 px-1.5 py-0.5 font-bold text-violet-900">未確認候補</span>
                            <span class="rounded border border-emerald-300 bg-emerald-50 px-1.5 py-0.5 font-bold text-emerald-900">G7: {{ selectedCandidate.g7_outcome }}</span>
                            <span class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-bold text-slate-700">
                                {{ selectedCandidate.counts_as_new ? '未リンク候補（仮置き未確定）' : (selectedCandidate.overlaps_kari_code ? `重複:${selectedCandidate.overlaps_kari_code}` : '同行別式・二重計上なし') }}
                            </span>
                        </div>
                        <h2 class="font-mono text-sm font-bold text-slate-900">
                            {{ selectedCandidate.token }} {{ selectedCandidate.operator }}
                        </h2>
                    </div>

                    <div class="mt-3 space-y-3">
                        <dl class="grid grid-cols-[78px_minmax(0,1fr)] gap-1.5 rounded border border-slate-200 bg-slate-50 p-2.5">
                            <dt class="font-semibold text-slate-500">
                                ファイル
                            </dt>
                            <dd class="break-all font-mono">
                                {{ selectedCandidate.file }}
                            </dd>
                            <dt class="font-semibold text-slate-500">
                                行番号
                            </dt>
                            <dd class="font-mono">
                                {{ selectedCandidate.start_line }}–{{ selectedCandidate.end_line }}
                            </dd>
                            <dt class="font-semibold text-slate-500">
                                バイト位置
                            </dt>
                            <dd class="font-mono">
                                {{ selectedCandidate.start_offset }}..{{ selectedCandidate.end_offset }} ({{ selectedCandidate.side }}辺)
                            </dd>
                            <dt class="font-semibold text-slate-500">
                                根拠状態
                            </dt>
                            <dd>confirmed_kari=false / G7 {{ selectedCandidate.g7_classification || selectedCandidate.g7_outcome }}</dd>
                        </dl>

                        <p class="rounded border border-violet-200 bg-violet-50 p-2.5 leading-relaxed text-violet-950">
                            {{ selectedCandidate.evidence_note }}
                        </p>

                        <div>
                            <h3 class="mb-1 font-bold text-slate-500">
                                コード引用
                            </h3>
                            <pre class="overflow-x-auto rounded bg-slate-900 p-2.5 font-mono text-[11px] leading-relaxed text-slate-100"><span class="mr-2 text-slate-500">{{ selectedCandidate.start_line }}</span>{{ selectedCandidate.full_line_quote }}</pre>
                        </div>

                        <div
                            v-if="sameSiteOccurrences.length > 1"
                            class="space-y-1.5"
                        >
                            <h3 class="font-bold text-slate-500">
                                同一行・同一定数の全出現 ({{ sameSiteOccurrences.length }}件を個別保持)
                            </h3>
                            <button
                                v-for="occ in sameSiteOccurrences"
                                :key="occ.id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border px-2 py-1.5 text-left font-mono text-[11px]"
                                :class="occ.id === selectedCandidate.id ? 'border-slate-900 bg-violet-100 font-bold text-violet-950' : 'border-dashed border-violet-300 bg-violet-50/70 text-slate-800 hover:bg-violet-100'"
                                @click="selectCandidate(occ)"
                            >
                                <span>{{ occ.operator }} @{{ occ.start_offset }}..{{ occ.end_offset }}</span>
                                <span>{{ candidateTag(occ) }}</span>
                            </button>
                        </div>

                        <div
                            v-if="selectedCandidate.enclosing_node_id && nodeById.get(selectedCandidate.enclosing_node_id)"
                            class="space-y-1"
                        >
                            <h3 class="font-bold text-slate-500">
                                包含ノード
                            </h3>
                            <button
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-slate-200 px-2.5 py-1.5 hover:bg-blue-50"
                                @click="selectAndRevealNode(selectedCandidate.enclosing_node_id)"
                            >
                                <span class="font-mono font-semibold">{{ nodeById.get(selectedCandidate.enclosing_node_id).displayName }}</span>
                                <span class="text-slate-500">{{ nodeById.get(selectedCandidate.enclosing_node_id).type }}</span>
                            </button>
                        </div>

                        <div class="space-y-2 rounded border border-orange-200 bg-orange-50/50 p-2.5">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-[11px] font-bold text-orange-950">仮置き管理への引き渡し（明示採用）</span>
                                <RouterLink
                                    v-if="selectedCandidate.adopted_kari_id"
                                    :to="{ name: 'karis.show', params: { kari: selectedCandidate.adopted_kari_id } }"
                                    class="rounded bg-orange-600 px-2 py-0.5 text-[10.5px] font-semibold text-white hover:bg-orange-700"
                                >
                                    採用済み仮置きを開く
                                </RouterLink>
                                <button
                                    v-else
                                    type="button"
                                    class="rounded border border-orange-500 bg-white px-2 py-0.5 text-[10.5px] font-semibold text-orange-900 hover:bg-orange-50"
                                    @click="adoptFormOpen = !adoptFormOpen"
                                >
                                    {{ adoptFormOpen ? '閉じる' : '仮置きとして採用' }}
                                </button>
                            </div>
                            <p
                                v-if="requiresDistinctConfirmation"
                                class="rounded border border-orange-200 bg-white px-2 py-1 text-[11px] text-orange-950"
                            >
                                既存の目印付き仮置き {{ selectedCandidate.overlaps_kari_code || '（対象不明）' }} と重複しています。
                                <RouterLink
                                    v-if="selectedCandidate.overlapping_kari_id"
                                    :to="{ name: 'karis.show', params: { kari: selectedCandidate.overlapping_kari_id } }"
                                    class="font-semibold underline"
                                >
                                    対象を開く
                                </RouterLink>
                                <span v-else>同一案件の対象を特定できないため、採用は保留されます。</span>
                            </p>
                            <p
                                v-if="adoptError"
                                class="rounded border border-rose-200 bg-rose-50 px-2 py-1 text-[11px] text-rose-900"
                            >
                                {{ adoptError }}
                            </p>
                            <form
                                v-if="adoptFormOpen && !selectedCandidate.adopted_kari_id"
                                class="space-y-1.5 rounded border border-orange-300 bg-white p-2 text-[11px]"
                                @submit.prevent="adoptCandidateAsKari"
                            >
                                <input
                                    v-model="adoptForm.description"
                                    type="text"
                                    required
                                    class="w-full rounded border border-slate-300 px-2 py-1"
                                    placeholder="仮置きの説明（必須）"
                                >
                                <label
                                    v-if="requiresDistinctConfirmation"
                                    class="flex items-start gap-1.5 text-orange-950"
                                >
                                    <input
                                        v-model="adoptForm.confirmDistinct"
                                        type="checkbox"
                                        required
                                        class="mt-0.5"
                                        :disabled="!selectedCandidate.overlapping_kari_id || adoptSaving"
                                    >
                                    <span>既存KARIとは別の未決事項であることを確認する</span>
                                </label>
                                <input
                                    v-model="adoptForm.reason"
                                    type="text"
                                    :required="requiresDistinctConfirmation"
                                    class="w-full rounded border border-slate-300 px-2 py-1"
                                    :placeholder="requiresDistinctConfirmation ? '別の未決事項として扱う理由（必須）' : '採用理由（任意）'"
                                >
                                <button
                                    type="submit"
                                    class="rounded bg-orange-600 px-3 py-1 font-semibold text-white hover:bg-orange-700 disabled:opacity-50"
                                    :disabled="adoptSaving || (requiresDistinctConfirmation && (!selectedCandidate.overlapping_kari_id || !adoptForm.confirmDistinct || !adoptForm.reason.trim()))"
                                >
                                    {{ adoptSaving ? '採用中…' : 'C-xxx として採用' }}
                                </button>
                            </form>
                        </div>

                        <div
                            v-if="selectedCandidate.role_prediction"
                            class="space-y-2 rounded border border-indigo-200 bg-indigo-50/60 p-2.5"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1">
                                <h3 class="font-bold text-indigo-950">
                                    推定役割（自動確定・除外なし）
                                </h3>
                                <span
                                    class="rounded px-1.5 py-0.5 text-[10px] font-bold"
                                    :class="selectedCandidate.role_prediction.contains_synthetic_source ? 'bg-amber-100 text-amber-900' : 'bg-emerald-100 text-emerald-900'"
                                >
                                    {{ selectedCandidate.role_prediction.contains_synthetic_source ? '人工教師＋人の事例' : '人の事例のみ' }}
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-1.5 text-xs">
                                <span class="rounded border border-indigo-300 bg-white px-2 py-0.5 font-bold text-indigo-950">
                                    {{ selectedCandidate.role_prediction.role_label || ROLE_LABELS[selectedCandidate.role_prediction.predicted_role] || '不明' }}
                                </span>
                                <span class="font-mono text-[11px] text-indigo-900/80">
                                    {{ selectedCandidate.role_prediction.confidence_status }}
                                </span>
                            </div>
                            <div
                                v-if="selectedCandidate.canonical_form"
                                class="font-mono text-[10px] text-indigo-900/80"
                            >
                                抽象構造: {{ selectedCandidate.canonical_form }}
                            </div>
                            <p class="text-[11px] leading-relaxed text-indigo-950/90">
                                {{ selectedCandidate.role_prediction.reason }}
                            </p>
                            <ul
                                v-if="selectedCandidate.unresolved_relations?.length"
                                class="list-disc space-y-0.5 pl-4 text-[10px] text-amber-900"
                            >
                                <li
                                    v-for="ur in selectedCandidate.unresolved_relations"
                                    :key="ur"
                                >
                                    未解析: {{ ur }}
                                </li>
                            </ul>
                        </div>

                        <div class="space-y-2 rounded border border-slate-200 bg-white p-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="font-bold text-slate-700">
                                    参考事例・判断履歴
                                </h3>
                                <button
                                    type="button"
                                    class="rounded border border-indigo-300 bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-indigo-900 hover:bg-indigo-100"
                                    :disabled="!precedentTarget"
                                    @click="togglePrecedentForm"
                                >
                                    {{ precedentFormOpen ? '閉じる' : '判断を事例保存' }}
                                </button>
                            </div>
                            <p
                                v-if="precedentSaving"
                                role="status"
                                class="text-xs text-indigo-800"
                            >
                                参考事例を保存中…
                            </p>
                            <p
                                v-if="feedbackError"
                                class="text-xs text-rose-900"
                            >
                                {{ feedbackError }}
                            </p>
                            <p
                                v-if="precedentSaveMessage"
                                role="status"
                                class="rounded border border-emerald-200 bg-emerald-50 px-2 py-1 text-[11px] text-emerald-900"
                            >
                                {{ precedentSaveMessage }}
                            </p>
                            <p
                                v-if="precedentSaveError"
                                role="alert"
                                class="rounded border border-rose-200 bg-rose-50 px-2 py-1 text-[11px] text-rose-900"
                            >
                                {{ precedentSaveError }}
                            </p>
                            <form
                                v-if="precedentFormOpen"
                                class="space-y-2 rounded border border-indigo-200 bg-indigo-50/40 p-2 text-[11px]"
                                @submit.prevent="savePrecedentFromCandidate"
                            >
                                <input
                                    v-model="precedentForm.title"
                                    :disabled="precedentSaving"
                                    type="text"
                                    class="w-full rounded border border-slate-300 bg-white px-2 py-1"
                                    placeholder="事例タイトル"
                                >
                                <select
                                    v-model="precedentForm.value_role"
                                    :disabled="precedentSaving"
                                    class="w-full rounded border border-slate-300 bg-white px-2 py-1"
                                >
                                    <option
                                        v-for="(label, key) in ROLE_LABELS"
                                        :key="key"
                                        :value="key"
                                    >
                                        役割: {{ label }}
                                    </option>
                                </select>
                                <div class="grid grid-cols-3 gap-1">
                                    <select
                                        v-model="precedentForm.candidate_disposition"
                                        :disabled="precedentSaving"
                                        class="rounded border border-slate-300 bg-white px-1 py-1"
                                    >
                                        <option
                                            v-for="(label, key) in DISPOSITION_LABELS"
                                            :key="key"
                                            :value="key"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                    <select
                                        v-model="precedentForm.spec_decision_status"
                                        :disabled="precedentSaving"
                                        class="rounded border border-slate-300 bg-white px-1 py-1"
                                    >
                                        <option
                                            v-for="(label, key) in SPEC_LABELS"
                                            :key="key"
                                            :value="key"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                    <select
                                        v-model="precedentForm.code_reflection_status"
                                        :disabled="precedentSaving"
                                        class="rounded border border-slate-300 bg-white px-1 py-1"
                                    >
                                        <option
                                            v-for="(label, key) in REFLECTION_LABELS"
                                            :key="key"
                                            :value="key"
                                        >
                                            {{ label }}
                                        </option>
                                    </select>
                                </div>
                                <label
                                    for="effective_evidence_types"
                                    class="block font-semibold"
                                >
                                    有効だった根拠種別（必須・1行1件）
                                </label>
                                <textarea
                                    id="effective_evidence_types"
                                    v-model="precedentForm.effective_evidence_types"
                                    aria-required="true"
                                    :disabled="precedentSaving"
                                    rows="2"
                                    class="w-full rounded border border-slate-300 bg-white px-2 py-1"
                                    placeholder="有効だった根拠種別（1行1件）"
                                />
                                <label
                                    for="conditions_to_verify"
                                    class="block font-semibold"
                                >
                                    確認すべき条件（必須・1行1件）
                                </label>
                                <textarea
                                    id="conditions_to_verify"
                                    v-model="precedentForm.conditions_to_verify"
                                    aria-required="true"
                                    :disabled="precedentSaving"
                                    rows="2"
                                    class="w-full rounded border border-slate-300 bg-white px-2 py-1"
                                    placeholder="確認すべき条件（1行1件）"
                                />
                                <label class="flex items-center gap-1.5 text-slate-700">
                                    <input
                                        v-model="precedentForm.is_shared_pattern"
                                        :disabled="precedentSaving"
                                        type="checkbox"
                                    >
                                    他プロジェクトへ共有する（既定はプロジェクト専用）
                                </label>
                                <button
                                    type="submit"
                                    class="rounded bg-indigo-600 px-3 py-1 font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                                    :disabled="precedentSaving"
                                >
                                    {{ precedentSaving ? '保存中…' : '参考事例として保存' }}
                                </button>
                            </form>

                            <template v-if="selectedCandidate.precedent_match?.status === 'matched'">
                                <div
                                    class="text-xs text-slate-700"
                                >
                                    参考情報です。今回の対象版・範囲で人間による確認が必要です。
                                    <ul class="list-disc space-y-1 pl-4">
                                        <li
                                            v-for="(check, index) in precedentChecks"
                                            :key="index"
                                            class="break-words"
                                        >
                                            <strong>{{ check.kind === 'evidence' ? '有効だった根拠種別' : '確認すべき条件' }}</strong>
                                            {{ check.text }}
                                        </li>
                                    </ul>
                                </div>
                                <div
                                    v-for="pr in selectedCandidate.precedent_match.matched_precedents"
                                    :key="pr.id"
                                    class="space-y-1.5 rounded border border-slate-200 bg-slate-50 p-2 text-[11px]"
                                >
                                    <div class="flex flex-wrap items-center justify-between gap-1">
                                        <span class="font-bold text-slate-900">{{ pr.title }}</span>
                                        <span
                                            class="rounded px-1.5 py-0.5 text-[10px] font-bold"
                                            :class="pr.role_source === 'synthetic_pretrain' ? 'bg-amber-100 text-amber-900' : 'bg-emerald-100 text-emerald-900'"
                                        >
                                            {{ pr.role_source === 'synthetic_pretrain' ? '人工教師' : '開発者確認済み' }}
                                        </span>
                                    </div>
                                    <div
                                        v-if="pr.can_edit === true && pr.candidate_disposition"
                                        class="flex flex-wrap gap-1 text-[10px] text-slate-700"
                                    >
                                        <span class="rounded bg-white px-1.5 py-0.5">採否: {{ DISPOSITION_LABELS[pr.candidate_disposition] || pr.candidate_disposition }}</span>
                                        <span class="rounded bg-white px-1.5 py-0.5">仕様: {{ SPEC_LABELS[pr.spec_decision_status] || pr.spec_decision_status }}</span>
                                        <span class="rounded bg-white px-1.5 py-0.5">反映: {{ REFLECTION_LABELS[pr.code_reflection_status] || pr.code_reflection_status }}</span>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <button
                                            type="button"
                                            class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-900 hover:bg-emerald-100 disabled:opacity-50"
                                            :disabled="feedbackSavingId === pr.id"
                                            @click="submitPrecedentFeedback(pr.id, 'helpful')"
                                        >
                                            役立った
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded border border-rose-300 bg-rose-50 px-2 py-0.5 text-[10px] font-semibold text-rose-900 hover:bg-rose-100 disabled:opacity-50"
                                            :disabled="feedbackSavingId === pr.id"
                                            @click="submitPrecedentFeedback(pr.id, 'not_helpful')"
                                        >
                                            役立たなかった
                                        </button>
                                        <template v-if="pr.can_edit === true">
                                            <select
                                                v-model="roleCorrectionDrafts[pr.id]"
                                                class="rounded border border-slate-300 bg-white px-1 py-0.5 text-[10px]"
                                            >
                                                <option value="">
                                                    役割を訂正…
                                                </option>
                                                <option
                                                    v-for="(label, key) in ROLE_LABELS"
                                                    :key="key"
                                                    :value="key"
                                                >
                                                    {{ label }}
                                                </option>
                                            </select>
                                            <button
                                                type="button"
                                                class="rounded border border-indigo-300 bg-white px-2 py-0.5 text-[10px] font-semibold text-indigo-900 hover:bg-indigo-100 disabled:opacity-50"
                                                :disabled="roleCorrectionSavingId === pr.id || !roleCorrectionDrafts[pr.id]"
                                                @click="correctPrecedentRole(pr.id)"
                                            >
                                                訂正保存
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </template>
                            <p
                                v-else
                                class="text-[11px] text-slate-500"
                            >
                                該当する過去事例なし（正常）。
                            </p>
                        </div>

                        <p class="rounded border border-dashed border-slate-300 bg-slate-50 p-2 text-[11px] text-slate-600">
                            質問案：未作成（本画面は保存済みグラフと G7 検証済み候補のみを表示し、外部 AI 呼出しや架空の質問文生成は行いません）。
                        </p>
                    </div>
                </template>

                <template v-else-if="selectedKari">
                    <div class="space-y-1.5 border-b border-slate-200 pb-3">
                        <div class="flex flex-wrap gap-1.5">
                            <span class="rounded border border-orange-300 bg-orange-50 px-1.5 py-0.5 font-bold text-orange-900">既知KARI</span>
                            <span class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-bold text-slate-700">{{ selectedKari.link_status }}</span>
                            <span
                                v-if="selectedKari.match_level"
                                class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-mono text-slate-700"
                            >
                                {{ selectedKari.match_level }}
                            </span>
                        </div>
                        <h2 class="text-sm font-bold text-slate-900">
                            {{ selectedKari.code }}: {{ selectedKari.description }}
                        </h2>
                    </div>

                    <div class="mt-3 space-y-3">
                        <dl class="grid grid-cols-[78px_minmax(0,1fr)] gap-1.5 rounded border border-slate-200 bg-slate-50 p-2.5">
                            <dt class="font-semibold text-slate-500">
                                出現ID
                            </dt>
                            <dd class="font-mono">
                                location_id #{{ selectedKari.location_id }}
                            </dd>
                            <dt class="font-semibold text-slate-500">
                                ファイル
                            </dt>
                            <dd class="break-all font-mono">
                                {{ selectedKari.file }}
                            </dd>
                            <dt class="font-semibold text-slate-500">
                                行番号
                            </dt>
                            <dd class="font-mono">
                                {{ selectedKari.line }}
                            </dd>
                            <dt class="font-semibold text-slate-500">
                                目印
                            </dt>
                            <dd>{{ selectedKari.marker_present ? 'あり' : 'なし（追跡継続）' }}</dd>
                            <dt class="font-semibold text-slate-500">
                                照合根拠
                            </dt>
                            <dd class="font-mono">
                                {{ selectedKari.basis || selectedKari.reason || '—' }}
                            </dd>
                        </dl>

                        <div
                            v-if="sameCodeKaris.length > 1"
                            class="space-y-1.5 rounded border border-orange-200 bg-orange-50/70 p-2.5"
                        >
                            <h3 class="font-bold text-orange-950">
                                同じ番号 {{ selectedKari.code }} の全出現 ({{ sameCodeKaris.length }}箇所 / location_id で区別)
                            </h3>
                            <button
                                v-for="occ in sameCodeKaris"
                                :key="occ.location_id"
                                type="button"
                                class="flex w-full items-center justify-between gap-2 rounded border px-2 py-1.5 text-left font-mono text-[11px]"
                                :class="occ.location_id === selectedKari.location_id ? 'border-slate-900 bg-orange-200 font-bold text-orange-950' : 'border-orange-300 bg-white text-slate-800 hover:bg-orange-100'"
                                @click="selectKari(occ)"
                            >
                                <span class="truncate">{{ occ.file }}:{{ occ.line }}</span>
                                <span class="shrink-0">#{{ occ.location_id }}</span>
                            </button>
                        </div>

                        <div>
                            <h3 class="mb-1 font-bold text-slate-500">
                                コード引用
                            </h3>
                            <pre class="overflow-x-auto rounded bg-slate-900 p-2.5 font-mono text-[11px] leading-relaxed text-slate-100"><span class="mr-2 text-slate-500">{{ selectedKari.line }}</span>{{ selectedKari.snippet }}</pre>
                        </div>

                        <div
                            v-if="selectedKari.node_id && nodeById.get(selectedKari.node_id)"
                            class="space-y-1"
                        >
                            <h3 class="font-bold text-slate-500">
                                紐付くノード
                            </h3>
                            <button
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-slate-200 px-2.5 py-1.5 hover:bg-blue-50"
                                @click="selectAndRevealNode(selectedKari.node_id)"
                            >
                                <span class="font-mono font-semibold">{{ nodeById.get(selectedKari.node_id).displayName }}</span>
                                <span class="text-slate-500">{{ nodeById.get(selectedKari.node_id).type }}</span>
                            </button>
                        </div>

                        <div
                            v-if="selectedKari.backward_impact"
                            class="space-y-2 rounded border p-2.5"
                            :class="selectedKari.backward_impact.impacted_nodes?.length ? 'border-blue-300 bg-blue-50/70' : 'border-slate-200 bg-slate-50'"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-1">
                                <h3 class="font-bold text-slate-800">
                                    影響可能性（G8 逆方向 CALLS）
                                </h3>
                                <span class="rounded border border-slate-300 bg-white px-1.5 py-0.5 font-mono text-[10px] text-slate-700">
                                    {{ selectedKari.backward_impact.engine }}
                                </span>
                            </div>
                            <dl class="grid grid-cols-[88px_minmax(0,1fr)] gap-1 text-[11px] text-slate-700">
                                <dt class="font-semibold text-slate-500">
                                    呼出方向
                                </dt>
                                <dd class="font-mono">
                                    呼出元 → 呼出先（CALLS 辺）
                                </dd>
                                <dt class="font-semibold text-slate-500">
                                    影響方向
                                </dt>
                                <dd class="font-mono">
                                    被呼出側 → 呼出元（逆方向探索）
                                </dd>
                                <dt class="font-semibold text-slate-500">
                                    探索結果
                                </dt>
                                <dd>{{ impactOutcomeLabel(selectedKari.backward_impact.outcome) }}</dd>
                            </dl>

                            <div
                                v-if="selectedKari.backward_impact.impacted_karis?.length"
                                class="space-y-1"
                            >
                                <div class="text-[11px] font-bold text-blue-950">
                                    影響可能性がある既知KARI ({{ selectedKari.backward_impact.impacted_karis.length }})
                                </div>
                                <button
                                    v-for="ik in selectedKari.backward_impact.impacted_karis"
                                    :key="ik.location_id"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded border border-orange-300 bg-orange-50 px-2 py-1.5 text-left hover:bg-orange-100"
                                    @click="selectKariByLocationId(ik.location_id)"
                                >
                                    <span class="truncate font-semibold text-orange-950">{{ ik.code }}: {{ ik.display_name }}</span>
                                    <span class="shrink-0 font-mono text-[10px] text-orange-800">depth {{ ik.depth }}</span>
                                </button>
                            </div>

                            <div
                                v-if="selectedKari.backward_impact.impacted_nodes?.length"
                                class="space-y-1"
                            >
                                <div class="text-[11px] font-bold text-slate-700">
                                    逆方向到達ノード ({{ selectedKari.backward_impact.impacted_nodes.length }})
                                </div>
                                <button
                                    v-for="inNode in selectedKari.backward_impact.impacted_nodes"
                                    :key="inNode.node_id"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded border border-blue-200 bg-white px-2 py-1.5 text-left hover:bg-blue-100"
                                    @click="selectAndRevealNode(inNode.node_id)"
                                >
                                    <span class="truncate font-mono font-semibold text-blue-950">{{ inNode.display_name }}</span>
                                    <span class="shrink-0 font-mono text-[10px] text-slate-600">
                                        depth {{ inNode.depth }}<template v-if="inNode.kari_codes?.length"> · {{ inNode.kari_codes.join(',') }}</template>
                                    </span>
                                </button>
                            </div>
                            <p
                                v-else-if="selectedKari.match_level === 'enclosing_fallback'"
                                class="text-[11px] text-slate-600"
                            >
                                ※ クラス定数は包含クラス（CLASS）へ粗粒度接続しているため、メソッド単位の CALLS 辺は直接付いていません。
                            </p>
                        </div>

                        <RouterLink
                            :to="{ name: 'karis.show', params: { kari: selectedKari.kari_id }, query: { location_id: String(selectedKari.location_id) } }"
                            class="inline-block rounded border border-blue-300 bg-blue-50 px-3 py-1.5 font-semibold text-blue-800 hover:bg-blue-100"
                        >
                            仮置き詳細画面（部分グラフ含む）を開く →
                        </RouterLink>
                    </div>
                </template>

                <template v-else-if="selectedNode">
                    <div class="space-y-1.5 border-b border-slate-200 pb-3">
                        <div class="flex flex-wrap gap-1.5">
                            <span class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-mono font-bold text-slate-700">{{ selectedNode.type }}</span>
                            <span class="rounded border border-slate-300 bg-slate-50 px-1.5 py-0.5 font-mono text-slate-600">L{{ selectedNode.start_line }}–{{ selectedNode.end_line }}</span>
                        </div>
                        <h2 class="break-words font-mono text-sm font-bold text-slate-900">
                            {{ selectedNode.name }}
                        </h2>
                        <p class="font-mono text-[11px] text-slate-500">
                            {{ selectedNode.path }}
                        </p>
                    </div>

                    <div class="mt-3 space-y-3">
                        <div
                            v-if="selectedNodeRelations.karis.length"
                            class="space-y-1"
                        >
                            <h3 class="font-bold text-slate-500">
                                このノードの既知KARI ({{ selectedNodeRelations.karis.length }})
                            </h3>
                            <button
                                v-for="k in selectedNodeRelations.karis"
                                :key="k.location_id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-orange-300 bg-orange-50 px-2.5 py-1.5 text-left"
                                @click="selectKari(k)"
                            >
                                <span class="font-semibold text-orange-950">{{ k.code }}: {{ truncate(k.description, 22) }}</span>
                                <span class="font-mono text-orange-800">L{{ k.line }}</span>
                            </button>
                        </div>

                        <div
                            v-if="selectedNodeRelations.candidates.length"
                            class="space-y-1"
                        >
                            <h3 class="font-bold text-slate-500">
                                G7検証済み候補 ({{ selectedNodeRelations.candidates.length }}出現)
                            </h3>
                            <button
                                v-for="c in selectedNodeRelations.candidates"
                                :key="c.id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-violet-300 bg-violet-50 px-2.5 py-1.5 text-left font-mono text-[11px]"
                                @click="selectCandidate(c)"
                            >
                                <span>{{ c.constant_name }} {{ c.operator }} @{{ c.start_offset }}</span>
                                <span>{{ candidateTag(c) }}</span>
                            </button>
                        </div>

                        <div
                            v-if="selectedNode.backward_impact"
                            class="space-y-2 rounded border p-2.5"
                            :class="selectedNode.backward_impact.impacted_nodes?.length ? 'border-blue-300 bg-blue-50/70' : 'border-slate-200 bg-slate-50'"
                        >
                            <h3 class="font-bold text-slate-800">
                                影響可能性（G8 逆方向 CALLS）
                            </h3>
                            <p class="text-[11px] text-slate-700">
                                呼出方向: <code>呼出元 → 呼出先</code> ／ 影響方向: <code>被呼出側 → 呼出元</code><br>
                                結果: {{ impactOutcomeLabel(selectedNode.backward_impact.outcome) }}
                            </p>
                            <div
                                v-if="selectedNode.backward_impact.impacted_nodes?.length"
                                class="space-y-1"
                            >
                                <button
                                    v-for="inNode in selectedNode.backward_impact.impacted_nodes"
                                    :key="inNode.node_id"
                                    type="button"
                                    class="flex w-full items-center justify-between gap-2 rounded border border-blue-200 bg-white px-2 py-1.5 text-left hover:bg-blue-100"
                                    @click="selectAndRevealNode(inNode.node_id)"
                                >
                                    <span class="truncate font-mono font-semibold text-blue-950">{{ inNode.display_name }}</span>
                                    <span class="shrink-0 font-mono text-[10px] text-slate-600">
                                        depth {{ inNode.depth }}<template v-if="inNode.kari_codes?.length"> · {{ inNode.kari_codes.join(',') }}</template>
                                    </span>
                                </button>
                            </div>
                        </div>

                        <div
                            v-if="selectedNodeRelations.outgoing.length"
                            class="space-y-1"
                        >
                            <h3 class="font-bold text-slate-500">
                                出力辺 / 呼出先・包含子 ({{ selectedNodeRelations.outgoing.length }})
                            </h3>
                            <button
                                v-for="rel in selectedNodeRelations.outgoing"
                                :key="rel.edge.id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-slate-200 px-2.5 py-1.5 text-left hover:bg-blue-50"
                                @click="selectAndRevealNode(rel.target.id)"
                            >
                                <span class="font-mono">{{ rel.target.displayName }}</span>
                                <span class="font-mono text-[10px] text-slate-500">{{ rel.edge.type }} / {{ rel.edge.status }}</span>
                            </button>
                        </div>

                        <div
                            v-if="selectedNodeRelations.incoming.length"
                            class="space-y-1"
                        >
                            <h3 class="font-bold text-slate-500">
                                入力辺 / 呼出元・包含親 ({{ selectedNodeRelations.incoming.length }})
                            </h3>
                            <button
                                v-for="rel in selectedNodeRelations.incoming"
                                :key="rel.edge.id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-slate-200 px-2.5 py-1.5 text-left hover:bg-blue-50"
                                @click="selectAndRevealNode(rel.source.id)"
                            >
                                <span class="font-mono">{{ rel.source.displayName }}</span>
                                <span class="font-mono text-[10px] text-slate-500">{{ rel.edge.type }} / {{ rel.edge.status }}</span>
                            </button>
                        </div>
                    </div>
                </template>

                <template v-else-if="selectedOos">
                    <div class="space-y-1.5 border-b border-slate-200 pb-3">
                        <span class="rounded border border-slate-300 bg-slate-100 px-1.5 py-0.5 font-bold text-slate-700">解析対象外 (out_of_scope)</span>
                        <h2 class="break-all font-mono text-sm font-bold text-slate-900">
                            {{ selectedOos.path }}
                        </h2>
                    </div>
                    <p class="mt-3 leading-relaxed text-slate-700">
                        理由: {{ selectedOos.reason || 'app/*.php 範囲外のため PHP 構造グラフには統合していません。' }}
                    </p>
                </template>

                <template v-else>
                    <div class="space-y-1.5 border-b border-slate-200 pb-3">
                        <div class="flex flex-wrap gap-1.5">
                            <span class="rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 font-bold text-emerald-800">
                                {{ mapData?.is_latest_import ? '最新版' : (mapData ? '過去版' : '未読込') }}
                            </span>
                            <span
                                v-if="mapData?.snapshot?.import_id"
                                class="rounded border border-slate-200 bg-slate-50 px-1.5 py-0.5 font-mono text-slate-600"
                            >
                                Import #{{ mapData.snapshot.import_id }}
                            </span>
                        </div>
                        <h2 class="text-sm font-bold text-slate-900">
                            {{ analysisStatus === 'succeeded' ? '確認箇所を選択してください' : analysisStatus }}
                        </h2>
                    </div>

                    <div class="mt-3 space-y-4">
                        <div class="space-y-1.5">
                            <h3 class="font-bold text-slate-500">
                                既知KARI ({{ !mapData || mapData.karis === null ? '未解析' : `${karis.length}件` }})
                            </h3>
                            <p
                                v-if="!mapData || mapData.karis === null"
                                class="text-slate-500"
                            >
                                未解析（0件ではありません）
                            </p>
                            <p
                                v-else-if="karis.length === 0"
                                class="text-slate-500"
                            >
                                既知KARI 0件
                            </p>
                            <button
                                v-for="k in karis"
                                :key="k.location_id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-orange-300 bg-orange-50 px-2.5 py-1.5 text-left hover:bg-orange-100"
                                @click="selectKari(k)"
                            >
                                <span class="truncate font-semibold text-orange-950">{{ k.code }}: {{ k.description }}</span>
                                <span class="ml-2 shrink-0 font-mono text-[10.5px] text-orange-800">{{ k.link_status === 'out_of_scope' ? '対象外' : `L${k.line}` }}<template v-if="hasDuplicateCode(k.code)"> #{{ k.location_id }}</template></span>
                            </button>
                        </div>

                        <div class="space-y-1.5">
                            <h3 class="font-bold text-slate-500">
                                G7検証済み 未確認候補 ({{ !mapData || mapData.candidates === null ? '未解析' : `${candidates.length}出現 / 未リンク ${mapData.counts?.candidate_new_count ?? 0}` }})
                            </h3>
                            <p
                                v-if="!mapData || mapData.candidates === null"
                                class="text-slate-500"
                            >
                                未解析（0件ではありません）
                            </p>
                            <p
                                v-else-if="candidates.length === 0"
                                class="text-slate-500"
                            >
                                G7検証済み候補 0件
                            </p>
                            <button
                                v-for="c in candidates"
                                :key="c.id"
                                type="button"
                                class="flex w-full items-center justify-between rounded border border-violet-300 bg-violet-50 px-2.5 py-1.5 text-left font-mono text-[11px] hover:bg-violet-100"
                                @click="selectCandidate(c)"
                            >
                                <span class="truncate text-violet-950">self::{{ c.constant_name }} {{ c.operator }} (@{{ c.start_offset }})</span>
                                <span class="ml-2 shrink-0 text-[10px] text-violet-800">{{ candidateTag(c) }}</span>
                            </button>
                        </div>
                    </div>
                </template>
            </aside>
        </div>

        <!-- 既存 graphLayout.mjs 比較モーダル -->
        <div
            v-if="showG5Modal"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="g5-modal-title"
            @click.self="showG5Modal = false"
        >
            <div class="flex max-h-[88vh] w-full max-w-4xl flex-col overflow-hidden rounded-xl bg-white shadow-2xl">
                <div class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-3">
                    <div>
                        <h2
                            id="g5-modal-title"
                            class="text-sm font-bold text-slate-900"
                        >
                            既存 <code>graphLayout.mjs</code>（G5）による描画結果
                        </h2>
                        <p class="mt-0.5 text-xs text-slate-600">
                            リポジトリ既存の <code>graphLayout.mjs</code> を無改造で読み込み、現在の保存済みグラフを描画しています。
                        </p>
                    </div>
                    <button
                        type="button"
                        class="rounded border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        @click="showG5Modal = false"
                    >
                        閉じる
                    </button>
                </div>
                <div class="flex-1 overflow-auto bg-slate-50 p-4">
                    <p
                        v-if="!g5Layout"
                        class="text-xs text-rose-700"
                    >
                        graphLayout.mjs でレイアウトを計算できませんでした。
                    </p>
                    <svg
                        v-else
                        :viewBox="`0 0 ${g5Layout.width} ${g5Layout.height}`"
                        :width="g5Layout.width"
                        :height="g5Layout.height"
                        class="mx-auto bg-white"
                        role="img"
                        aria-label="既存 graphLayout.mjs 描画"
                    >
                        <path
                            v-for="edge in g5Layout.edges"
                            :key="edge.id"
                            :d="edge.d"
                            fill="none"
                            stroke="#475569"
                            stroke-width="1.5"
                            :stroke-dasharray="edge.status === 'candidate' ? '6 4' : undefined"
                        />
                        <g
                            v-for="node in g5Layout.nodes"
                            :key="node.id"
                            :transform="`translate(${node.x},${node.y})`"
                        >
                            <rect
                                x="-100"
                                y="-24"
                                width="200"
                                height="48"
                                rx="5"
                                fill="#fff"
                                stroke="#334155"
                                stroke-width="1.5"
                            />
                            <text
                                y="-6"
                                text-anchor="middle"
                                font-size="11"
                            >
                                {{ node.type }} · #{{ node.id }}
                            </text>
                            <text
                                y="12"
                                text-anchor="middle"
                                font-size="11"
                            >
                                {{ truncate(node.name, 24) }}
                            </text>
                        </g>
                    </svg>
                </div>
            </div>
        </div>
    </section>
</template>
