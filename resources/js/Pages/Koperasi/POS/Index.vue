<script setup>
import { ref, computed, watch, onMounted, onUnmounted, nextTick } from 'vue'
import { Head, useForm, router } from '@inertiajs/vue3'
import PosLayout from '@/Layouts/PosLayout.vue'
import { IconKoperasi, IconVoucher, IconArsip } from '@/Components/Icons'
import { printReceiptElement } from '@/utils/printReceipt'

const props = defineProps({
    cashier: {
        type: Object,
        default: () => ({ name: 'Petugas Koperasi', role: 'Petugas Koperasi', is_admin: false }),
    },
    products: {
        type: Array,
        default: () => [],
    },
    categories: {
        type: Array,
        default: () => [],
    },
    activeDiscounts: {
        type: Array,
        default: () => [],
    },
    todayStats: {
        type: Object,
        default: () => ({ sales_count: 0, total_gross: 0, voucher_used: 0, rfid_used: 0, cash_received: 0, date: '' }),
    },
    recentTransactions: {
        type: Array,
        default: () => [],
    },
    storeInfo: {
        type: Object,
        default: () => ({ name: 'Koperasi Rabbani' }),
    },
    lastReceipt: {
        type: Object,
        default: null,
    },
})

// ─── Sound FX Synthesizer (Web Audio API) ────────────────────
const isSoundMuted = ref(false)
let audioCtx = null
const getAudioContext = () => {
    if (!audioCtx && typeof window !== 'undefined') {
        const AudioContextClass = window.AudioContext || window.webkitAudioContext
        if (AudioContextClass) audioCtx = new AudioContextClass()
    }
    return audioCtx
}
const playBeep = (freq = 880, duration = 0.08, type = 'sine') => {
    if (isSoundMuted.value) return
    try {
        const ctx = getAudioContext()
        if (!ctx) return
        if (ctx.state === 'suspended') ctx.resume()
        const osc = ctx.createOscillator()
        const gain = ctx.createGain()
        osc.type = type
        osc.frequency.setValueAtTime(freq, ctx.currentTime)
        gain.gain.setValueAtTime(0.15, ctx.currentTime)
        gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + duration)
        osc.connect(gain)
        gain.connect(ctx.destination)
        osc.start()
        osc.stop(ctx.currentTime + duration)
    } catch (e) {}
}
const playSuccessSound = () => {
    playBeep(987.77, 0.06)
    setTimeout(() => playBeep(1318.51, 0.12), 70)
}
const playErrorSound = () => {
    playBeep(330, 0.1, 'square')
    setTimeout(() => playBeep(260, 0.15, 'square'), 120)
}

// ─── Format Rupiah ──────────────────────────────────────────
const formatRupiah = (val) => {
    const num = Number(val) || 0
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(num)
}

// ─── Catalog & Filter State ─────────────────────────────────
const selectedCategory = ref('Semua')
const searchProduct = ref('')
const allCategories = computed(() => ['Semua', ...props.categories])

const isTop20Mode = computed(() => !searchProduct.value.trim() && selectedCategory.value === 'Semua')

const filteredProducts = computed(() => {
    const list = props.products.filter(p => {
        const matchCategory = selectedCategory.value === 'Semua' || p.category === selectedCategory.value
        const q = searchProduct.value.toLowerCase().trim()
        const matchSearch = !q || p.name.toLowerCase().includes(q) || (p.barcode && p.barcode.toLowerCase().includes(q))
        return matchCategory && matchSearch
    })
    return isTop20Mode.value ? list.slice(0, 20) : list
})

// ─── Cart State ─────────────────────────────────────────────
const cart = ref([])

const addToCart = (product) => {
    if (product.stock <= 0) {
        playErrorSound()
        alert('Stok produk habis!')
        return
    }

    const existingIndex = cart.value.findIndex(item => item.id === product.id)
    if (existingIndex > -1) {
        if (cart.value[existingIndex].qty < product.stock) {
            cart.value[existingIndex].qty++
            cart.value[existingIndex].subtotal = cart.value[existingIndex].qty * cart.value[existingIndex].price
            playBeep(1100, 0.05)
        } else {
            playErrorSound()
            alert('Jumlah di keranjang sudah mencapai batas stok!')
        }
    } else {
        cart.value.push({
            id: product.id,
            name: product.name,
            category: product.category || '',
            price: Number(product.price),
            qty: 1,
            unit: product.unit || 'Pcs',
            subtotal: Number(product.price),
            max_stock: product.stock,
        })
        playBeep(880, 0.05)
    }
}

const updateQty = (index, delta) => {
    const item = cart.value[index]
    const newQty = item.qty + delta
    if (newQty <= 0) {
        removeFromCart(index)
    } else if (newQty <= item.max_stock) {
        item.qty = newQty
        item.subtotal = item.qty * item.price
        playBeep(900, 0.04)
    } else {
        playErrorSound()
        alert('Jumlah melebihi stok yang tersedia!')
    }
}

const removeFromCart = (index) => {
    cart.value.splice(index, 1)
    playBeep(440, 0.05)
}

const clearCart = () => {
    if (cart.value.length === 0) return
    if (confirm('Kosongkan keranjang belanja?')) {
        cart.value = []
        appliedVoucher.value = null
        playBeep(400, 0.08)
    }
}

// ─── Barcode Scanner & Voucher State ────────────────────────
const scannerInputRef = ref(null)
const customer = ref(null)
const appliedVoucher = ref(null)
const scanNotification = ref({ type: '', message: '' })

const showScanNotice = (msg, type = 'success') => {
    scanNotification.value = { type, message: msg }
    setTimeout(() => {
        scanNotification.value = { type: '', message: '' }
    }, 3000)
}

// Handle Search / USB Barcode Scanner (Enter): cocokkan barcode produk dan langsung masuk keranjang
const handleProductSearchOrBarcode = () => {
    const raw = searchProduct.value.trim()
    if (!raw) return

    const exactBarcode = props.products.find(p => p.barcode && p.barcode.toLowerCase() === raw.toLowerCase())
    if (exactBarcode) {
        addToCart(exactBarcode)
        showScanNotice(`"${exactBarcode.name}" ditambahkan ke keranjang.`)
        searchProduct.value = ''
        return
    }

    if (filteredProducts.value.length === 1) {
        const single = filteredProducts.value[0]
        addToCart(single)
        showScanNotice(`"${single.name}" ditambahkan ke keranjang.`)
        searchProduct.value = ''
    } else {
        playErrorSound()
        showScanNotice(`Barcode "${raw}" tidak ditemukan.`, 'error')
    }
}

// Lookup Voucher Code
const checkVoucherCode = async (code) => {
    try {
        const res = await fetch(route('koperasi.pos.check'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
            },
            body: JSON.stringify({ code }),
        })
        const data = await res.json()
        if (res.ok && data.success && data.status === 'valid') {
            appliedVoucher.value = data.voucher
            if (!customer.value && data.voucher.user) {
                customer.value = {
                    id: data.voucher.user.id,
                    name: data.voucher.user.name,
                    nip: data.voucher.user.nip,
                    divisi: data.voucher.user.divisi,
                    rfid_uid: data.voucher.user.rfid_uid,
                    coop_balance: data.voucher.user.coop_balance || 0,
                    formatted_balance: formatRupiah(data.voucher.user.coop_balance || 0),
                }
            }
            playSuccessSound()
            showScanNotice(`Voucher ${data.voucher.code} valid senilai ${data.voucher.formatted_value}!`)
        } else {
            playErrorSound()
            showScanNotice(data.message || 'Kode tidak dikenali.', 'error')
        }
    } catch (e) {
        playErrorSound()
        showScanNotice('Gagal memvalidasi kode voucher.', 'error')
    }
}

// Konversi voucher ke saldo kartu RFID langsung dari POS
const isConvertingVoucher = ref(false)
const convertVoucherToCardBalance = async () => {
    if (!appliedVoucher.value) return
    isConvertingVoucher.value = true
    try {
        const res = await fetch(route('koperasi.pos.convert-voucher'), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '',
            },
            body: JSON.stringify({
                voucher_code: appliedVoucher.value.code,
                user_id: customer.value?.id,
            }),
        })
        const data = await res.json()
        if (res.ok && data.success) {
            playSuccessSound()
            if (customer.value) {
                customer.value.coop_balance = data.new_balance
                customer.value.formatted_balance = data.formatted_balance
            }
            appliedVoucher.value = null
            showScanNotice(data.message)
        } else {
            playErrorSound()
            alert(data.message || 'Gagal mentransfer voucher ke saldo kartu.')
        }
    } catch (e) {
        playErrorSound()
        alert('Terjadi kesalahan jaringan.')
    } finally {
        isConvertingVoucher.value = false
    }
}

const removeCustomer = () => {
    customer.value = null
    appliedVoucher.value = null
}

const removeVoucher = () => {
    appliedVoucher.value = null
    playBeep(500, 0.05)
}

// ─── Financial Calculations ─────────────────────────────────
const cartTotalGross = computed(() => {
    return cart.value.reduce((sum, item) => sum + item.subtotal, 0)
})

const selectedDiscountId = ref('auto')

const eligibleDiscounts = computed(() => {
    if (cart.value.length === 0 || cartTotalGross.value <= 0) return []
    const custType = customer.value?.customer_type || null
    const subType = customer.value?.member_sub_type || (custType === 'user' ? 'pegawai' : null)

    return props.activeDiscounts
        .map((d) => {
            if (d.member_type) {
                if (d.member_type === 'registered' && !customer.value) return null
                if (d.member_type === 'pegawai' && custType !== 'user') return null
                if (!['registered', 'pegawai'].includes(d.member_type) && !(custType === 'member' && subType === d.member_type)) return null
            }

            const eligibleSub = cart.value.reduce((sum, item) => {
                if (!d.product_category || item.category === d.product_category) {
                    return sum + item.subtotal
                }
                return sum
            }, 0)

            if (eligibleSub <= 0 || eligibleSub < (Number(d.min_purchase) || 0)) return null

            let amt = 0
            if (d.discount_type === 'percentage') {
                amt = Math.round(eligibleSub * (Math.min(100, Math.max(0, Number(d.discount_value))) / 100))
                if (d.max_discount && Number(d.max_discount) > 0) {
                    amt = Math.min(amt, Number(d.max_discount))
                }
            } else {
                amt = Math.min(eligibleSub, Math.max(0, Number(d.discount_value)))
            }
            amt = Math.min(amt, cartTotalGross.value)
            if (amt <= 0) return null

            return { ...d, calculated_amount: amt }
        })
        .filter(Boolean)
        .sort((a, b) => b.calculated_amount - a.calculated_amount)
})

const appliedDiscount = computed(() => {
    if (selectedDiscountId.value === 'none' || eligibleDiscounts.value.length === 0) return null
    if (selectedDiscountId.value !== 'auto') {
        const picked = eligibleDiscounts.value.find(d => d.id === Number(selectedDiscountId.value))
        if (picked) return picked
    }
    return eligibleDiscounts.value[0]
})

const promoDiscount = computed(() => appliedDiscount.value ? appliedDiscount.value.calculated_amount : 0)

const voucherDiscount = computed(() => {
    if (!appliedVoucher.value) return 0
    const val = Number(appliedVoucher.value.reward_numeric) || 50000
    const afterDiscount = Math.max(0, cartTotalGross.value - promoDiscount.value)
    return Math.min(val, afterDiscount)
})

const cartNetPayable = computed(() => {
    return Math.max(0, cartTotalGross.value - promoDiscount.value - voucherDiscount.value)
})

// ─── Checkout & Payment Modal State ─────────────────────────
const showPaymentModal = ref(false)
const paymentMethod = ref('cash') // 'cash', 'rfid_card', 'voucher', 'split', 'qris'
const cashReceived = ref(0)
const checkoutNotes = ref('')
const isProcessing = ref(false)
const customerMode = ref('umum') // 'umum' | 'member'
const customerSearchQuery = ref('')
const customerSearchResults = ref([])
const isSearchingCustomer = ref(false)
const modalVoucherCode = ref('')
let customerSearchTimer = null

const fetchCustomerSuggestions = async (query = '') => {
    isSearchingCustomer.value = true
    try {
        const res = await fetch(route('koperasi.pos.customers', { q: query }))
        const data = await res.json()
        customerSearchResults.value = data.customers || []
    } catch {
        customerSearchResults.value = []
    } finally {
        isSearchingCustomer.value = false
    }
}

watch(customerSearchQuery, (val) => {
    clearTimeout(customerSearchTimer)
    customerSearchTimer = setTimeout(() => fetchCustomerSuggestions(val), 250)
})

const switchCustomerMode = (mode) => {
    customerMode.value = mode
    if (mode === 'umum') {
        customer.value = null
        appliedVoucher.value = null
        if (paymentMethod.value === 'rfid_card' || paymentMethod.value === 'bon' || paymentMethod.value === 'split') {
            paymentMethod.value = 'cash'
        }
    } else if (!customer.value && customerSearchResults.value.length === 0) {
        fetchCustomerSuggestions('')
    }
}

const selectModalCustomer = (picked) => {
    customer.value = picked
    customerMode.value = 'member'
    customerSearchQuery.value = ''
    if (appliedVoucher.value && picked.customer_type !== 'user') {
        appliedVoucher.value = null
    }
    if (picked.coop_balance >= cartNetPayable.value) {
        paymentMethod.value = 'rfid_card'
    }
}

const applyModalVoucherCode = async () => {
    const code = modalVoucherCode.value.trim()
    if (!code) return
    await checkVoucherCode(code)
    if (appliedVoucher.value) {
        modalVoucherCode.value = ''
        customerMode.value = 'member'
        if (cartNetPayable.value === 0) {
            paymentMethod.value = 'voucher'
        }
    }
}

watch(cartNetPayable, (val) => {
    if (showPaymentModal.value) {
        cashReceived.value = val
    }
})

const openPaymentModal = () => {
    if (cart.value.length === 0) return
    customerMode.value = customer.value ? 'member' : 'umum'
    modalVoucherCode.value = ''
    cashReceived.value = cartNetPayable.value
    // Default smart payment method
    if (cartNetPayable.value === 0 && voucherDiscount.value > 0) {
        paymentMethod.value = 'voucher'
    } else if (customer.value && customer.value.coop_balance >= cartNetPayable.value) {
        paymentMethod.value = 'rfid_card'
    } else {
        paymentMethod.value = 'cash'
    }
    showPaymentModal.value = true
}

// Quick cash buttons
const setQuickCash = (amount) => {
    if (amount === 'pas') {
        cashReceived.value = cartNetPayable.value
    } else {
        cashReceived.value = Number(amount)
    }
}

const changeAmount = computed(() => {
    if (paymentMethod.value === 'cash') {
        return Math.max(0, (Number(cashReceived.value) || 0) - cartNetPayable.value)
    } else if (paymentMethod.value === 'split') {
        const remaining = Math.max(0, cartNetPayable.value - (customer.value?.coop_balance || 0))
        return Math.max(0, (Number(cashReceived.value) || 0) - remaining)
    }
    return 0
})

// Submit Checkout
const submitCheckout = () => {
    if (cart.value.length === 0 || isProcessing.value) return

    // Validasi saldo jika bayar pakai kartu RFID
    if (paymentMethod.value === 'rfid_card') {
        if (!customer.value) {
            alert('Wajib tap/masukkan kartu RFID guru terlebih dahulu!')
            return
        }
        if (customer.value.coop_balance < cartNetPayable.value) {
            alert('Saldo kartu RFID tidak mencukupi! Silakan pilih metode Split (Kartu + Tunai).')
            return
        }
    }

    if (paymentMethod.value === 'bon' && !customer.value) {
        alert('Pilih Pegawai atau Member terlebih dahulu untuk transaksi BON!')
        return
    }

    isProcessing.value = true

    router.post(route('koperasi.pos.checkout'), {
        items: cart.value.map(i => ({
            id: i.id,
            name: i.name,
            price: i.price,
            qty: i.qty,
            subtotal: i.subtotal,
        })),
        total_amount: cartTotalGross.value,
        payment_method: paymentMethod.value,
        customer_type: customer.value?.customer_type || 'user',
        customer_id: customer.value?.id || null,
        discount_id: selectedDiscountId.value !== 'auto' && selectedDiscountId.value !== 'none' ? Number(selectedDiscountId.value) : null,
        skip_discount: selectedDiscountId.value === 'none',
        voucher_code: appliedVoucher.value?.code || null,
        cash_paid: Number(cashReceived.value) || 0,
        notes: checkoutNotes.value,
    }, {
        preserveScroll: true,
        onSuccess: () => {
            playSuccessSound()
            cart.value = []
            appliedVoucher.value = null
            customer.value = null
            showPaymentModal.value = false
            isProcessing.value = false
            activeReceipt.value = props.lastReceipt || null
        },
        onError: (err) => {
            playErrorSound()
            isProcessing.value = false
        },
    })
}

// ─── Thermal Receipt Modal ──────────────────────────────────
const activeReceipt = ref(null)

const printReceipt = () => {
    printReceiptElement('receipt-print-area')
}

// ─── Keyboard Shortcuts ─────────────────────────────────────
const handleKeyDown = (e) => {
    if (e.key === 'F2') {
        e.preventDefault()
        scannerInputRef.value?.focus()
    }
    if (e.key === 'F4') {
        e.preventDefault()
        if (cart.value.length > 0 && !showPaymentModal.value) {
            openPaymentModal()
        }
    }
    if (e.key === 'Escape') {
        if (showPaymentModal.value) showPaymentModal.value = false
        if (activeReceipt.value) activeReceipt.value = null
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeyDown)
    nextTick(() => {
        scannerInputRef.value?.focus()
    })
    if (props.lastReceipt) {
        activeReceipt.value = props.lastReceipt
    }
})

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeyDown)
})
</script>

<template>
    <Head title="POS Koperasi Rabbani — SD Muhammadiyah 1 Krian" />

    <PosLayout>
        <!-- ── Top Notification Banner ── -->
        <div
            v-if="scanNotification.message"
            class="px-4 py-2 text-xs font-bold text-center transition-colors z-40"
            :class="scanNotification.type === 'error' ? 'bg-rose-600 text-white' : 'bg-emerald-600 text-white'"
        >
            {{ scanNotification.message }}
        </div>

        <!-- ── Crisp Daily Cashier Summary Strip ── -->
        <div class="bg-white border-b border-slate-200 px-4 py-2 flex flex-wrap items-center justify-between gap-3 text-xs">
            <div class="flex flex-wrap items-center gap-4 tabular-nums">
                <div>
                    <span class="text-slate-500">Transaksi hari ini:</span>
                    <span class="ml-1 font-bold text-slate-900">{{ todayStats?.sales_count || 0 }}</span>
                </div>
                <div>
                    <span class="text-slate-500">Omzet:</span>
                    <span class="ml-1 font-bold text-emerald-700">{{ formatRupiah(todayStats?.total_gross || 0) }}</span>
                </div>
                <div class="hidden sm:block">
                    <span class="text-slate-500">Kas Laci:</span>
                    <span class="ml-1 font-semibold text-slate-700">{{ formatRupiah(todayStats?.cash_received || 0) }}</span>
                </div>
                <div class="hidden sm:block">
                    <span class="text-slate-500">Bank/QRIS:</span>
                    <span class="ml-1 font-semibold text-indigo-700">{{ formatRupiah(todayStats?.qris_received || 0) }}</span>
                </div>
                <div class="hidden sm:block">
                    <span class="text-slate-500">Top Up:</span>
                    <span class="ml-1 font-semibold text-sky-700">{{ formatRupiah(todayStats?.topup_amount || 0) }}</span>
                </div>
                <div>
                    <span class="text-slate-500">Pemasukan Hari Ini:</span>
                    <span class="ml-1 font-bold text-teal-700">{{ formatRupiah(todayStats?.total_income_today || 0) }}</span>
                </div>
                <div class="hidden md:block">
                    <span class="text-slate-500">RFID:</span>
                    <span class="ml-1 font-semibold text-slate-700">{{ formatRupiah(todayStats?.rfid_used || 0) }}</span>
                </div>
                <div class="hidden md:block">
                    <span class="text-slate-500">Voucher:</span>
                    <span class="ml-1 font-semibold text-slate-700">{{ formatRupiah(todayStats?.voucher_used || 0) }}</span>
                </div>
            </div>
            <div class="text-slate-500 font-medium">
                Kasir: <span class="font-semibold text-slate-800">{{ cashier?.name }}</span>
            </div>
        </div>

        <!-- ── Main POS Workspace: Two Column Layout ── -->
        <div class="flex-1 flex flex-col lg:flex-row overflow-hidden min-h-0 bg-slate-100">

            <!-- ══════════════════════════════════════════════════════════
                 LEFT PANEL: Product Catalog & Barcode Scanner (Flex-1)
                 ══════════════════════════════════════════════════════════ -->
            <div class="flex-1 flex flex-col min-w-0 min-h-0 border-r border-slate-200 bg-slate-50">

                <!-- 1. Wide Product Search & Barcode Scanner Bar -->
                <div class="p-2.5 bg-white border-b border-slate-200 flex items-center gap-2 shadow-xs flex-shrink-0">
                    <div class="relative flex-1 w-full">
                        <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-emerald-600">
                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                        </div>
                        <input
                            ref="scannerInputRef"
                            type="text"
                            v-model="searchProduct"
                            @keydown.enter.prevent="handleProductSearchOrBarcode"
                            autocomplete="off"
                            placeholder="Cari nama barang atau scan barcode produk (Enter untuk tambah ke keranjang)..."
                            class="w-full pl-9 pr-24 py-2 bg-slate-50 hover:bg-white border border-emerald-500/50 rounded-xl text-xs sm:text-sm text-slate-800 placeholder-slate-400 focus:outline-none focus:bg-white focus:border-emerald-600 focus:ring-2 focus:ring-emerald-500/20 transition-colors"
                        />
                        <button
                            v-if="searchProduct"
                            type="button"
                            @click="searchProduct = ''"
                            class="absolute inset-y-1 right-16 px-2 text-slate-400 hover:text-slate-600 text-xs font-bold"
                            title="Bersihkan pencarian"
                        >
                            ✕
                        </button>
                        <button
                            type="button"
                            @click="handleProductSearchOrBarcode"
                            class="absolute inset-y-1 right-1 px-3 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-bold transition-colors shadow-xs"
                        >
                            Scan
                        </button>
                    </div>
                </div>

                <!-- 2. Category Filter Pills -->
                <div class="px-3 py-1.5 bg-white/80 border-b border-slate-200 flex items-center justify-between gap-2 overflow-x-auto scrollbar-none flex-shrink-0">
                    <div class="flex items-center gap-1.5">
                        <button
                            v-for="cat in allCategories"
                            :key="cat"
                            type="button"
                            @click="selectedCategory = cat"
                            class="px-3 py-1 rounded-lg text-xs font-bold transition-colors whitespace-nowrap"
                            :class="selectedCategory === cat ? 'bg-emerald-600 text-white shadow-sm shadow-emerald-600/20' : 'bg-slate-100 text-slate-600 hover:bg-slate-200 hover:text-slate-900'"
                        >
                            {{ cat }}
                        </button>
                    </div>
                    <span v-if="isTop20Mode && products.length > 20" class="text-[10px] text-slate-400 whitespace-nowrap hidden xl:inline">
                        20 terlaris (cari untuk semua {{ products.length }} barang)
                    </span>
                </div>

                <!-- 3. Product Grid (Compact Cards) -->
                <div class="flex-1 min-h-0 p-2.5 overflow-y-auto">
                    <div v-if="filteredProducts.length > 0" class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-5 xl:grid-cols-5 gap-2">
                        <div
                            v-for="product in filteredProducts"
                            :key="product.id"
                            @click="addToCart(product)"
                            class="group relative bg-white hover:bg-emerald-50/20 border border-slate-200 hover:border-emerald-400/80 rounded-lg p-2 flex flex-col justify-between cursor-pointer transition-colors duration-150 active:scale-95 shadow-xs hover:shadow-sm"
                            :class="{'opacity-50 pointer-events-none': product.stock <= 0}"
                        >
                            <div>
                                <div class="flex items-center justify-between gap-1 mb-1">
                                    <span class="text-[9px] font-bold uppercase tracking-wider px-1 py-0.5 rounded bg-slate-100 text-slate-500 truncate max-w-[60%]">
                                        {{ product.category }}
                                    </span>
                                    <span
                                        class="text-[9px] font-bold px-1 py-0.5 rounded whitespace-nowrap"
                                        :class="product.stock > 10 ? 'bg-emerald-50 text-emerald-700' : (product.stock > 0 ? 'bg-amber-50 text-amber-700' : 'bg-rose-50 text-rose-700')"
                                    >
                                        {{ product.stock > 0 ? `${product.stock}` : 'Habis' }}
                                    </span>
                                </div>
                                <h4 class="text-[11px] font-bold text-slate-800 group-hover:text-emerald-700 line-clamp-2 leading-snug">
                                    {{ product.name }}
                                </h4>
                            </div>

                            <div class="mt-1.5 pt-1.5 border-t border-slate-100 flex items-center justify-between">
                                <span class="text-[11px] font-black text-emerald-600">
                                    {{ formatRupiah(product.price) }}
                                </span>
                                <span class="w-5 h-5 rounded bg-emerald-50 text-emerald-600 group-hover:bg-emerald-600 group-hover:text-white flex items-center justify-center text-xs font-bold transition-colors">
                                    +
                                </span>
                            </div>
                        </div>
                    </div>

                    <div v-else class="h-full flex flex-col items-center justify-center text-slate-400 text-xs py-12">
                        <svg class="w-12 h-12 mb-2 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" /></svg>
                        <p>Tidak ada produk yang cocok dengan pencarian.</p>
                    </div>
                </div>

            </div>

            <!-- ══════════════════════════════════════════════════════════
                 RIGHT PANEL: POS Shopping Cart & Register (w-full lg:w-96)
                 ══════════════════════════════════════════════════════════ -->
            <div class="w-full lg:w-96 flex flex-col bg-white border-l border-slate-200 h-full min-h-0 overflow-hidden flex-shrink-0 shadow-sm">

                <!-- 1. Cart Items Table -->
                <div class="flex-1 min-h-0 p-3 overflow-y-auto">
                    <div class="flex items-center justify-between pb-2 mb-2 border-b border-slate-200 text-xs">
                        <span class="font-bold text-slate-700">Keranjang Belanja ({{ cart.length }})</span>
                        <button
                            v-if="cart.length > 0"
                            type="button"
                            @click="clearCart"
                            class="text-[11px] text-rose-600 hover:underline font-medium"
                        >
                            Kosongkan
                        </button>
                    </div>

                    <div v-if="cart.length > 0" class="space-y-2">
                        <div
                            v-for="(item, idx) in cart"
                            :key="item.id"
                            class="p-2 rounded-xl bg-slate-50 border border-slate-200 flex items-center justify-between text-xs hover:border-slate-300 transition-colors"
                        >
                            <div class="min-w-0 pr-2 flex-1">
                                <div class="font-bold text-slate-800 truncate">{{ item.name }}</div>
                                <div class="text-[11px] text-slate-500 font-mono">{{ formatRupiah(item.price) }} / {{ item.unit }}</div>
                            </div>

                            <div class="flex items-center gap-1.5 flex-shrink-0">
                                <button
                                    type="button"
                                    @click="updateQty(idx, -1)"
                                    class="w-6 h-6 rounded bg-white hover:bg-slate-100 text-slate-700 font-bold flex items-center justify-center border border-slate-200"
                                >
                                    -
                                </button>
                                <span class="w-7 text-center font-mono font-bold text-slate-800">{{ item.qty }}</span>
                                <button
                                    type="button"
                                    @click="updateQty(idx, 1)"
                                    class="w-6 h-6 rounded bg-white hover:bg-slate-100 text-slate-700 font-bold flex items-center justify-center border border-slate-200"
                                >
                                    +
                                </button>
                                <span class="font-mono font-black text-emerald-600 w-16 text-right">
                                    {{ formatRupiah(item.subtotal) }}
                                </span>
                            </div>
                        </div>
                    </div>

                    <div v-else class="h-40 flex flex-col items-center justify-center text-slate-400 text-xs">
                        <svg class="w-8 h-8 mb-1 text-slate-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" /></svg>
                        <p class="font-medium text-slate-500">Keranjang masih kosong</p>
                        <p class="text-[10px] text-slate-400">Klik produk untuk menambahkan</p>
                    </div>
                </div>

                <!-- 3. Cart Checkout Summary & Action -->
                <div class="flex-shrink-0 p-3 bg-slate-50 border-t border-slate-200 space-y-2">
                    <div class="space-y-1 text-xs">
                        <div class="flex justify-between text-slate-600">
                            <span>Subtotal Belanja:</span>
                            <span class="font-mono font-bold text-slate-800">{{ formatRupiah(cartTotalGross) }}</span>
                        </div>
                        <div v-if="eligibleDiscounts.length > 0" class="space-y-1">
                            <div class="flex items-center justify-between gap-2">
                                <select
                                    v-model="selectedDiscountId"
                                    class="flex-1 px-2 py-1 rounded-lg border border-emerald-200 bg-emerald-50/70 text-[11px] font-bold text-emerald-800 focus:outline-none"
                                >
                                    <option value="auto">Promo Otomatis ({{ eligibleDiscounts[0].name }})</option>
                                    <option v-for="d in eligibleDiscounts" :key="d.id" :value="d.id">
                                        {{ d.name }} (-{{ formatRupiah(d.calculated_amount) }})
                                    </option>
                                    <option value="none">Tanpa Diskon</option>
                                </select>
                                <span v-if="promoDiscount > 0" class="font-mono font-bold text-emerald-700 whitespace-nowrap">
                                    - {{ formatRupiah(promoDiscount) }}
                                </span>
                            </div>
                        </div>
                        <div v-if="voucherDiscount > 0" class="flex justify-between text-amber-700 font-bold">
                            <span>Voucher Habit:</span>
                            <span class="font-mono">- {{ formatRupiah(voucherDiscount) }}</span>
                        </div>
                        <div class="flex justify-between text-base font-black text-slate-900 pt-1 border-t border-slate-200">
                            <span>Total Tagihan:</span>
                            <span class="text-emerald-600 font-mono text-lg">{{ formatRupiah(cartNetPayable) }}</span>
                        </div>
                    </div>

                    <!-- Checkout Button (Waroong POS Big Button) -->
                    <button
                        type="button"
                        @click="openPaymentModal"
                        :disabled="cart.length === 0"
                        class="w-full py-3.5 rounded-xl font-black text-white text-sm bg-gradient-to-r from-emerald-600 to-teal-600 hover:from-emerald-700 hover:to-teal-700 active:scale-[0.99] disabled:opacity-40 disabled:cursor-not-allowed shadow-md shadow-emerald-600/20 transition-all flex items-center justify-center gap-2"
                    >
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                        <span>BAYAR SEKARANG (F4)</span>
                    </button>
                </div>

            </div>

        </div>

        <!-- ══════════════════════════════════════════════════════════
             MODAL PEMBAYARAN KASIR (WAROONG POS MULTI-PAYMENT)
             ══════════════════════════════════════════════════════════ -->
        <div
            v-if="showPaymentModal"
            class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto"
            @click.self="showPaymentModal = false"
        >
            <div class="bg-white border border-slate-200 rounded-2xl max-w-lg w-full p-6 shadow-2xl relative space-y-5 text-slate-800">

                <!-- Header Modal -->
                <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div>
                        <h3 class="text-base font-black text-slate-900">Pembayaran Kasir POS</h3>
                        <p class="text-xs text-slate-500">Total Tagihan: <strong class="text-emerald-600 text-sm">{{ formatRupiah(cartNetPayable) }}</strong></p>
                    </div>
                    <button type="button" @click="showPaymentModal = false" class="text-slate-400 hover:text-slate-600 p-1">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <!-- Pilihan Pelanggan (Umum / Member) & Voucher saat Checkout -->
                <div class="space-y-3 p-3.5 rounded-xl bg-slate-50 border border-slate-200">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-bold text-slate-600 uppercase tracking-wider">Pelanggan</span>
                        <div class="inline-flex rounded-lg bg-white border border-slate-200 p-0.5 text-xs">
                            <button
                                type="button"
                                @click="switchCustomerMode('umum')"
                                class="px-3 py-1 rounded-md font-bold transition-colors"
                                :class="customerMode === 'umum' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100'"
                            >
                                Umum
                            </button>
                            <button
                                type="button"
                                @click="switchCustomerMode('member')"
                                class="px-3 py-1 rounded-md font-bold transition-colors"
                                :class="customerMode === 'member' ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-100'"
                            >
                                Member / Pegawai
                            </button>
                        </div>
                    </div>

                    <div v-if="customerMode === 'member'" class="space-y-2">
                        <div v-if="customer" class="flex items-center justify-between p-2.5 rounded-lg bg-emerald-50 border border-emerald-200 text-xs">
                            <div>
                                <div class="font-bold text-slate-900">{{ customer.name }}</div>
                                <div class="text-[11px] text-slate-500">{{ customer.nip }} · {{ customer.divisi }} · Saldo: <strong class="text-emerald-700">{{ customer.formatted_balance }}</strong></div>
                            </div>
                            <button type="button" @click="removeCustomer" class="text-[11px] font-bold text-rose-600 hover:underline">Ganti</button>
                        </div>
                        <div v-else class="space-y-1.5">
                            <input
                                v-model="customerSearchQuery"
                                type="text"
                                placeholder="Cari nama pegawai / member / NIP / tap RFID..."
                                class="w-full px-3 py-2 bg-white border border-slate-300 rounded-lg text-xs focus:outline-none focus:border-emerald-500"
                            />
                            <div v-if="isSearchingCustomer" class="text-[11px] text-slate-400 px-1">Mencari pelanggan...</div>
                            <div v-else-if="customerSearchResults.length" class="max-h-32 overflow-y-auto divide-y divide-slate-100 bg-white border border-slate-200 rounded-lg">
                                <button
                                    v-for="c in customerSearchResults"
                                    :key="`${c.customer_type}-${c.id}`"
                                    type="button"
                                    @click="selectModalCustomer(c)"
                                    class="w-full text-left px-3 py-1.5 hover:bg-emerald-50 text-xs flex items-center justify-between"
                                >
                                    <span><strong>{{ c.name }}</strong> <span class="text-slate-400">({{ c.divisi }})</span></span>
                                    <span class="font-mono text-[11px] text-emerald-700 font-bold">{{ c.formatted_balance }}</span>
                                </button>
                            </div>
                        </div>

                        <!-- Voucher Habit di dalam Modal Checkout -->
                        <div class="pt-2 border-t border-slate-200/80 space-y-1.5">
                            <div class="flex items-center justify-between text-[11px] font-bold text-amber-800">
                                <span>Voucher Habit</span>
                                <button v-if="appliedVoucher" type="button" @click="removeVoucher" class="text-rose-600 hover:underline">Hapus Voucher</button>
                            </div>
                            <div v-if="appliedVoucher" class="p-2 rounded-lg bg-amber-50 border border-amber-200 flex items-center justify-between text-xs">
                                <span class="font-mono font-bold text-slate-800">{{ appliedVoucher.code }}</span>
                                <span class="font-black text-amber-700">{{ appliedVoucher.formatted_value }}</span>
                            </div>
                            <template v-else>
                                <div v-if="customer?.active_vouchers?.length" class="flex flex-wrap gap-1.5">
                                    <button
                                        v-for="v in customer.active_vouchers"
                                        :key="v.id"
                                        type="button"
                                        @click="checkVoucherCode(v.code)"
                                        class="px-2.5 py-1 rounded-lg bg-amber-100 hover:bg-amber-200 text-amber-900 text-[11px] font-bold border border-amber-300"
                                    >
                                        Pakai {{ v.code }} ({{ v.reward_value }})
                                    </button>
                                </div>
                                <div class="flex gap-1.5">
                                    <input
                                        v-model="modalVoucherCode"
                                        type="text"
                                        placeholder="Atau ketik kode voucher (SDAM-VCR-...)"
                                        @keyup.enter="applyModalVoucherCode"
                                        class="flex-1 px-2.5 py-1.5 bg-white border border-slate-300 rounded-lg text-xs font-mono"
                                    />
                                    <button
                                        type="button"
                                        @click="applyModalVoucherCode"
                                        class="px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white text-xs font-bold"
                                    >
                                        Pakai
                                    </button>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Metode Pembayaran Selector -->
                <div class="space-y-2">
                    <label class="text-xs font-bold text-slate-600 uppercase tracking-wider block">Pilih Metode Pembayaran</label>
                    <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                        <!-- Tunai -->
                        <button
                            type="button"
                            @click="paymentMethod = 'cash'"
                            class="p-3 rounded-xl border text-center transition-all"
                            :class="paymentMethod === 'cash' ? 'bg-emerald-50 border-emerald-500 text-emerald-800 font-black shadow-xs' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                        >
                            <span class="text-lg block">💵</span>
                            <span class="text-xs mt-1 block">Tunai</span>
                        </button>

                        <!-- Saldo Kartu RFID -->
                        <button
                            type="button"
                            @click="paymentMethod = 'rfid_card'"
                            class="p-3 rounded-xl border text-center transition-all"
                            :class="paymentMethod === 'rfid_card' ? 'bg-emerald-50 border-emerald-500 text-emerald-800 font-black shadow-xs' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                        >
                            <span class="text-lg block">💳</span>
                            <span class="text-xs mt-1 block">Kartu RFID</span>
                        </button>

                        <!-- Split (Kartu RFID + Tunai) -->
                        <button
                            type="button"
                            @click="paymentMethod = 'split'"
                            class="p-3 rounded-xl border text-center transition-all"
                            :class="paymentMethod === 'split' ? 'bg-emerald-50 border-emerald-500 text-emerald-800 font-black shadow-xs' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                        >
                            <span class="text-lg block">⚖️</span>
                            <span class="text-xs mt-1 block">RFID + Tunai</span>
                        </button>

                        <!-- QRIS -->
                        <button
                            type="button"
                            @click="paymentMethod = 'qris'"
                            class="p-3 rounded-xl border text-center transition-all"
                            :class="paymentMethod === 'qris' ? 'bg-emerald-50 border-emerald-500 text-emerald-800 font-black shadow-xs' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                        >
                            <span class="text-lg block">📱</span>
                            <span class="text-xs mt-1 block">QRIS</span>
                        </button>

                        <!-- BON / Kasbon -->
                        <button
                            type="button"
                            @click="paymentMethod = 'bon'"
                            class="p-3 rounded-xl border text-center transition-all"
                            :class="paymentMethod === 'bon' ? 'bg-amber-50 border-amber-500 text-amber-800 font-black shadow-xs' : 'bg-slate-50 border-slate-200 text-slate-600 hover:bg-slate-100'"
                        >
                            <span class="text-lg block">📝</span>
                            <span class="text-xs mt-1 block">BON</span>
                        </button>
                    </div>
                </div>

                <!-- Input Tunai (Jika Cash atau Split) -->
                <div v-if="paymentMethod === 'cash' || paymentMethod === 'split'" class="space-y-3 p-4 bg-slate-50 rounded-xl border border-slate-200">
                    <div>
                        <label class="block text-xs font-bold text-slate-600 mb-1">
                            {{ paymentMethod === 'split' ? 'Nominal Tunai Tambahan (Rp)' : 'Nominal Uang Tunai Diterima (Rp)' }}
                        </label>
                        <input
                            type="number"
                            v-model.number="cashReceived"
                            step="1000"
                            class="w-full px-4 py-2.5 bg-white border border-slate-300 rounded-xl font-mono text-xl font-black text-slate-900 focus:outline-none focus:border-emerald-500 focus:ring-2 focus:ring-emerald-500/20"
                        />
                    </div>

                    <!-- Quick Cash Chips -->
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            type="button"
                            @click="setQuickCash('pas')"
                            class="px-2.5 py-1 rounded bg-white hover:bg-slate-100 border border-slate-200 text-xs font-bold text-slate-700"
                        >
                            Uang Pas
                        </button>
                        <button
                            v-for="amt in [10000, 20000, 50000, 100000]"
                            :key="amt"
                            type="button"
                            @click="setQuickCash(amt)"
                            class="px-2.5 py-1 rounded bg-white hover:bg-slate-100 border border-slate-200 text-xs font-bold text-slate-700"
                        >
                            {{ formatRupiah(amt) }}
                        </button>
                    </div>

                    <!-- Kembalian Display -->
                    <div class="pt-2 border-t border-slate-200 flex justify-between items-center text-xs">
                        <span class="text-slate-600 font-medium">Kembalian:</span>
                        <span class="text-lg font-black text-emerald-600 font-mono">{{ formatRupiah(changeAmount) }}</span>
                    </div>
                </div>

                <!-- Info BON / Kasbon -->
                <div v-if="paymentMethod === 'bon'" class="p-4 bg-amber-50 rounded-xl border border-amber-200 text-xs space-y-1">
                    <div class="font-bold text-amber-900">Catat sebagai BON / Piutang Belanja</div>
                    <template v-if="customer">
                        <p class="text-slate-700">Pelanggan: <strong>{{ customer.name }}</strong> ({{ customer.divisi }})</p>
                        <p class="text-slate-600">BON aktif saat ini: <strong class="text-amber-700">{{ formatRupiah(customer.current_bon || 0) }}</strong><span v-if="customer.bon_limit > 0"> • Limit: {{ formatRupiah(customer.bon_limit) }}</span></p>
                    </template>
                    <p v-else class="text-rose-700 font-medium">⚠️ Scan kartu RFID atau ketik nama Pegawai / Member terlebih dahulu untuk transaksi BON.</p>
                </div>

                <!-- Info Saldo Kartu RFID jika memilih RFID -->
                <div v-if="paymentMethod === 'rfid_card' || paymentMethod === 'split'" class="p-4 bg-emerald-50 rounded-xl border border-emerald-200 text-xs space-y-1">
                    <div class="font-bold text-emerald-800 flex items-center gap-1.5">
                        <svg class="w-4 h-4 text-emerald-600" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" /></svg>
                        <span>Pembayaran Saldo Kartu RFID Presensi Guru</span>
                    </div>
                    <p v-if="customer" class="text-slate-700">Guru: <strong>{{ customer.name }}</strong> (Saldo: <strong class="text-emerald-700">{{ customer.formatted_balance }}</strong>)</p>
                    <p v-else class="text-amber-700 font-medium">⚠️ Silakan tap kartu RFID guru pada input scanner terlebih dahulu.</p>
                </div>

                <!-- Action Button Checkout -->
                <div class="flex gap-2.5 pt-2">
                    <button
                        type="button"
                        @click="showPaymentModal = false"
                        class="w-1/3 py-3 rounded-xl bg-slate-100 hover:bg-slate-200 text-xs font-bold text-slate-700 transition-colors"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        @click="submitCheckout"
                        :disabled="isProcessing"
                        class="w-2/3 py-3 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-black shadow-md shadow-emerald-600/20 transition-all flex items-center justify-center gap-1.5"
                    >
                        <span>{{ isProcessing ? 'MEMPROSES...' : 'SELESAIKAN & CETAK STRUK' }}</span>
                    </button>
                </div>

            </div>
        </div>

        <!-- ══════════════════════════════════════════════════════════
             STRUK THERMAL PRINTER MODAL (58mm / 80mm AUTO-PRINT)
             ══════════════════════════════════════════════════════════ -->
        <div
            v-if="activeReceipt"
            class="fixed inset-0 z-50 bg-black/80 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto"
            @click.self="activeReceipt = null"
        >
            <div class="bg-white text-slate-900 rounded-2xl max-w-sm w-full p-5 shadow-2xl relative space-y-4">
                <button
                    type="button"
                    @click="activeReceipt = null"
                    class="absolute top-3 right-3 text-slate-400 hover:text-slate-600 p-1"
                >
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>

                <!-- Thermal Paper Layout -->
                <div id="receipt-print-area" class="font-mono text-xs text-slate-800 space-y-2.5 pb-2 border-b border-dashed border-slate-300">
                    <div class="text-center space-y-0.5">
                        <h3 class="font-black text-sm uppercase tracking-tight">{{ activeReceipt.store_name }}</h3>
                        <p class="text-[10px] text-slate-500">{{ activeReceipt.store_address }}</p>
                        <p class="text-[10px] text-slate-500">Telp: {{ activeReceipt.store_phone }}</p>
                    </div>

                    <div class="border-t border-b border-dashed border-slate-300 py-1.5 space-y-0.5 text-[10px]">
                        <div class="flex justify-between">
                            <span>No. TRX:</span>
                            <span class="font-bold">{{ activeReceipt.transaction_code }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Tanggal:</span>
                            <span>{{ activeReceipt.date_time }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Kasir:</span>
                            <span>{{ activeReceipt.cashier_name }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Pelanggan:</span>
                            <span class="font-bold">{{ activeReceipt.customer_name }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>Metode:</span>
                            <span class="uppercase font-bold">{{ activeReceipt.payment_method }}</span>
                        </div>
                    </div>

                    <!-- Items List -->
                    <div class="space-y-1.5 text-[11px]">
                        <div v-for="(it, i) in activeReceipt.items" :key="i">
                            <div class="font-bold text-slate-900">{{ it.name }}</div>
                            <div class="flex justify-between text-[10px] text-slate-600">
                                <span>{{ it.qty }} x {{ formatRupiah(it.price) }}</span>
                                <span class="font-bold text-slate-800">{{ formatRupiah(it.subtotal) }}</span>
                            </div>
                        </div>

                        <div class="border-t border-dashed border-slate-300 pt-1 flex justify-between font-bold">
                            <span>Subtotal:</span>
                            <span>{{ formatRupiah(activeReceipt.total_gross) }}</span>
                        </div>

                        <div v-if="activeReceipt.discount_amount > 0" class="flex justify-between text-emerald-700 font-bold">
                            <span>Diskon ({{ activeReceipt.discount_name || 'Promo' }}):</span>
                            <span>- {{ formatRupiah(activeReceipt.discount_amount) }}</span>
                        </div>

                        <div v-if="activeReceipt.voucher_amount > 0" class="flex justify-between text-emerald-700 font-bold">
                            <span>Voucher Habit:</span>
                            <span>- {{ formatRupiah(activeReceipt.voucher_amount) }}</span>
                        </div>

                        <div class="flex justify-between font-black text-sm border-t border-slate-400 pt-1">
                            <span>Total Bayar:</span>
                            <span>{{ formatRupiah(activeReceipt.payable_amount) }}</span>
                        </div>

                        <div v-if="activeReceipt.rfid_paid_amount > 0" class="flex justify-between text-[10px]">
                            <span>Dibayar Saldo RFID:</span>
                            <span>{{ formatRupiah(activeReceipt.rfid_paid_amount) }}</span>
                        </div>

                        <div v-if="activeReceipt.cash_paid_amount > 0" class="flex justify-between text-[10px]">
                            <span>Dibayar Tunai:</span>
                            <span>{{ formatRupiah(activeReceipt.cash_paid_amount) }}</span>
                        </div>

                        <div v-if="activeReceipt.change_amount > 0" class="flex justify-between font-bold text-[10px]">
                            <span>Kembalian Tunai:</span>
                            <span>{{ formatRupiah(activeReceipt.change_amount) }}</span>
                        </div>

                        <div v-if="activeReceipt.bon_amount > 0" class="flex justify-between font-bold text-[10px] text-amber-800">
                            <span>Dicatat BON (Piutang):</span>
                            <span>{{ formatRupiah(activeReceipt.bon_amount) }}</span>
                        </div>

                        <div v-if="activeReceipt.customer_balance !== null && activeReceipt.customer_balance !== undefined" class="flex justify-between text-[10px] font-bold text-emerald-800 pt-1 border-t border-dashed border-slate-300">
                            <span>Sisa Saldo Kartu RFID:</span>
                            <span>{{ formatRupiah(activeReceipt.customer_balance) }}</span>
                        </div>
                    </div>

                    <div class="text-center pt-2 text-[9px] text-slate-500 whitespace-pre-line leading-relaxed">
                        {{ activeReceipt.receipt_footer }}
                    </div>
                </div>

                <div class="flex gap-2">
                    <button
                        type="button"
                        @click="printReceipt"
                        class="flex-1 py-2.5 px-4 rounded-xl font-bold text-white bg-emerald-600 hover:bg-emerald-700 transition-colors text-xs flex items-center justify-center gap-1"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" /></svg>
                        <span>Cetak Struk Thermal</span>
                    </button>
                    <button
                        type="button"
                        @click="activeReceipt = null"
                        class="py-2.5 px-4 rounded-xl font-bold text-slate-700 bg-slate-100 hover:bg-slate-200 transition-colors text-xs"
                    >
                        Selesai
                    </button>
                </div>
            </div>
        </div>

    </PosLayout>
</template>
