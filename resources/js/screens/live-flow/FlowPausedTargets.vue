<script type="text/ecmascript-6">
    import formatters from './formatters';

    export default {
        mixins: [formatters],

        props: {
            targets: { type: Array, default: () => [] },
            controlling: { type: Array, default: () => [] },
        },

        emits: ['resume', 'remove'],

        methods: {
            label(target) {
                return target.type === 'class' ? this.shortJobName(target.value) : target.value;
            },

            age(target) {
                return Math.max(0, Math.floor(Date.now() / 1000) - Number(target.paused_at ?? 0));
            },

            queueList(target) {
                return (target.queues ?? []).map(queue => queue.queue).join(', ');
            },

            isControlling(target) {
                return this.controlling.includes(target.key);
            },
        },
    };
</script>

<template>
    <div class="lf-runs lf-runs-paused" v-if="targets.length">
        <div class="lf-runs-head">
            <span class="lf-runs-title">Paused jobs</span>
            <span class="lf-runs-scope">by class or run, across every queue</span>
        </div>

        <div class="lf-run-row" v-for="target in targets" :key="target.key">
            <div class="lf-run-row-key" :title="target.value">
                <span class="lf-run-kind">{{ target.type }}</span>
                {{ label(target) }}
            </div>

            <div class="lf-run-figures">
                <span class="lf-run-figure">
                    <b>{{ formatNumber(target.parked ?? 0) }}</b>
                    <span>parked</span>
                </span>
                <span class="lf-run-figure lf-run-figure-clock">
                    <b>{{ formatDuration(age(target)) }}</b>
                    <span>paused</span>
                </span>
                <span class="lf-run-figure" v-if="queueList(target)">
                    <span>{{ queueList(target) }}</span>
                </span>
            </div>

            <div class="lf-run-row-actions">
                <button
                    class="lf-mini-btn lf-mini-btn-safe"
                    type="button"
                    :disabled="isControlling(target)"
                    @click="$emit('resume', target)"
                >{{ isControlling(target) ? 'working…' : 'resume' }}</button>
                <button
                    class="lf-mini-btn lf-mini-btn-danger"
                    type="button"
                    :disabled="isControlling(target)"
                    @click="$emit('remove', target)"
                >remove</button>
            </div>
        </div>
    </div>
</template>
