<script setup>
import { computed } from 'vue'

const props = defineProps({
    value: { type: String, required: true },
    height: { type: Number, default: 36 },
    barWidth: { type: Number, default: 1.4 },
})

// Standard Code 128 pattern table (indices 0..106)
const PATTERNS = [
    '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
    '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
    '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
    '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
    '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
    '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
    '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
    '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
    '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
    '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
    '114131','311141','411131','211412','211214','211232','2331112',
]

const encoded = computed(() => {
    const text = String(props.value || '').trim()
    if (!text) return { bars: [], totalWidth: 0 }

    const codes = [104] // Start Code B
    let checksum = 104
    for (let i = 0; i < text.length; i++) {
        const charCode = text.charCodeAt(i)
        const val = charCode >= 32 && charCode <= 126 ? charCode - 32 : 0
        codes.push(val)
        checksum += val * (i + 1)
    }
    codes.push(checksum % 103)
    codes.push(106) // Stop

    const bars = []
    let x = 10 // Quiet zone (10 modules)
    for (const code of codes) {
        const pattern = PATTERNS[code] || ''
        for (let j = 0; j < pattern.length; j++) {
            const w = Number(pattern[j])
            if (j % 2 === 0) {
                bars.push({ x, w })
            }
            x += w
        }
    }
    const totalWidth = x + 10 // Trailing quiet zone

    return { bars, totalWidth }
})
</script>

<template>
    <svg
        v-if="encoded.totalWidth > 0"
        :viewBox="`0 0 ${encoded.totalWidth} ${height}`"
        class="w-full h-auto bg-white rounded-md"
        shape-rendering="crispEdges"
        role="img"
        :aria-label="`Barcode ${value}`"
    >
        <rect x="0" y="0" :width="encoded.totalWidth" :height="height" fill="#ffffff" />
        <rect
            v-for="(bar, idx) in encoded.bars"
            :key="idx"
            :x="bar.x"
            y="2"
            :width="bar.w"
            :height="height - 4"
            fill="#000000"
        />
    </svg>
</template>
