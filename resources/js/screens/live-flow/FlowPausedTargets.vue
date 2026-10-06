<script type="text/ecmascript-6">
    import formatters from './formatters';

    export default {
        mixins: [formatters],

        props: {
            targets: { type: Array, default: () => [] },
            controlling: { type: Array, default: () => [] },
        },

        emits: ['resume', 'remove'],

        computed: {
            totalParked() {
                return this.targets.reduce((sum, target) => sum + Number(target.parked ?? 0), 0);
            },
        },

        methods: {
            /**
             * The part of the name an operator recognises first.
             */
            title(target) {
                return target.type === 'class' ? this.shortJobName(target.value) : target.value;
            },

            /**
             * The namespace a class lives in, shown quietly under its name.
             */
            namespace(target) {
                if (target.type !== 'class') return null;

                const parts = String(target.value).split('\\');

                return parts.length > 1 ? parts.slice(0, -1).join('\\') : null;
            },

            pausedFor(target) {
                return Math.max(0, Math.floor(Date.now() / 1000) - Number(target.paused_at ?? 0));
            },

            queueNames(target) {
                return (target.queues ?? []).map(queue => queue.queue).join(', ');
            },

            isControlling(target) {
                return this.controlling.includes(target.key);
            },
        },
    };
</script>

<template>
    <section class="lf-bay" v-if="targets.length" aria-labelledby="lf-bay-title">
        <header class="lf-bay-head">
            <h3 class="lf-bay-title" id="lf-bay-title">Paused jobs</h3>
            <span class="lf-bay-total">{{ formatNumber(totalParked) }} parked</span>
        </header>

        <ul class="lf-bay-list">
            <li class="lf-bay-row" v-for="target in targets" :key="target.key">
                <div class="lf-bay-count" :class="{ 'lf-bay-count-empty': !Number(target.parked ?? 0) }">
                    <b>{{ formatNumber(target.parked ?? 0) }}</b>
                    <span>parked</span>
                </div>

                <div class="lf-bay-body">
                    <div class="lf-bay-name" :title="target.value">
                        <span class="lf-bay-kind">{{ target.type === 'class' ? 'Class' : 'Run' }}</span>
                        <span class="lf-bay-label lf-bay-label-key" v-if="target.type === 'run'"><template
                            v-for="(part, index) in target.value.split(':')"
                            :key="index"
                        ><span class="lf-bay-seg">{{ part }}{{ index < target.value.split(':').length - 1 ? ':' : '' }}</span><wbr></template></span>
                        <span class="lf-bay-label" v-else>{{ title(target) }}</span>
                    </div>
                    <div class="lf-bay-ns" v-if="namespace(target)">{{ namespace(target) }}</div>
                    <div class="lf-bay-meta">
                        Paused {{ formatDuration(pausedFor(target)) }} ago<template v-if="queueNames(target)"> on {{ queueNames(target) }}</template>
                    </div>
                </div>

                <div class="lf-bay-actions">
                    <button
                        class="lf-bay-resume"
                        type="button"
                        :disabled="isControlling(target)"
                        @click="$emit('resume', target)"
                    >{{ isControlling(target) ? 'Working…' : 'Resume' }}</button>
                    <button
                        class="lf-bay-remove"
                        type="button"
                        :disabled="isControlling(target)"
                        :aria-label="`Remove every ${title(target)} job`"
                        @click="$emit('remove', target)"
                    >Remove</button>
                </div>
            </li>
        </ul>
    </section>
</template>
