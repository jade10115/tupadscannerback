<template>
  <div v-if="modelValue" class="fixed inset-0 z-[60] bg-slate-950/70 flex items-center justify-center p-2 sm:p-4">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-[1600px] h-[94vh] flex flex-col overflow-hidden border border-slate-200">
      <!-- Header -->
      <div class="bg-teal-800 text-white px-5 py-3.5 flex items-center justify-between gap-3 shrink-0">
        <div class="min-w-0">
          <h3 class="font-extrabold text-base">Upload Filled Walk-in Forms</h3>
          <p class="text-[11px] text-teal-100 truncate">{{ project?.project_name }}</p>
        </div>
        <button @click="requestClose" class="text-teal-100 hover:text-white font-bold text-2xl leading-none cursor-pointer">&times;</button>
      </div>

      <!-- STAGE 1: UPLOAD -->
      <div v-if="stage === 'upload'" class="flex-1 overflow-y-auto p-6">
        <div class="max-w-2xl mx-auto space-y-4">
          <label
            @dragover.prevent="dragOver = true"
            @dragleave.prevent="dragOver = false"
            @drop.prevent="onDrop"
            :class="dragOver ? 'border-teal-500 bg-teal-50' : 'border-slate-300 bg-slate-50'"
            class="block border-2 border-dashed rounded-2xl p-10 text-center cursor-pointer transition"
          >
            <input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="hidden" @change="onFilesPicked" />
            <p class="text-3xl mb-2">📄</p>
            <p class="text-sm font-extrabold text-slate-800">Drop scanned PDF(s) here, or click to browse</p>
            <p class="text-xs text-slate-500 mt-1">PDF, JPG or PNG &bull; one form per page</p>
          </label>

          <div v-if="files.length" class="border border-slate-200 rounded-xl divide-y divide-slate-200">
            <div v-for="(f, i) in files" :key="f.name + i" class="px-3.5 py-2 flex items-center justify-between text-xs">
              <span class="font-semibold text-slate-800 truncate">{{ f.name }}</span>
              <span class="flex items-center gap-3 shrink-0">
                <span class="text-slate-500">{{ (f.size / 1024 / 1024).toFixed(2) }} MB</span>
                <button @click="files.splice(i, 1)" class="text-rose-600 font-bold cursor-pointer">Remove</button>
              </span>
            </div>
          </div>

          <div v-if="scanErrors.length" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs text-rose-800 space-y-1">
            <p v-for="(e, i) in scanErrors" :key="i">&bull; {{ e }}</p>
          </div>

          <div class="p-3.5 rounded-xl bg-amber-50 border border-amber-200 text-[11px] text-amber-900 space-y-1">
            <p class="font-extrabold">For best accuracy</p>
            <p>&bull; Scan at 300 DPI, black &amp; white or grayscale, pages straight and uncropped.</p>
            <p>&bull; Print the form at 100% scale (the corner marks and boxes help the reader).</p>
            <p>&bull; Every form is shown beside its scan for checking. Nothing is saved until you approve it.</p>
          </div>

          <button
            @click="startScan"
            :disabled="files.length === 0"
            class="w-full py-3 rounded-xl bg-teal-700 hover:bg-teal-800 text-white font-extrabold text-sm cursor-pointer disabled:opacity-40"
          >
            Read Forms
          </button>
        </div>
      </div>

      <!-- STAGE 2: SCANNING -->
      <div v-else-if="stage === 'scanning'" class="flex-1 flex items-center justify-center p-6">
        <div class="w-full max-w-lg text-center space-y-4">
          <p class="text-sm font-extrabold text-slate-800">Processing bulk forms in the background...</p>
          <div class="w-full h-3 bg-slate-100 rounded-full overflow-hidden">
            <div class="h-full bg-gradient-to-r from-teal-500 to-emerald-500 transition-all"
                 :style="{ width: progress.total ? Math.min(100, (progress.done / progress.total) * 100) + '%' : '5%' }"></div>
          </div>
          <p class="text-xs text-slate-500">{{ progress.done }} / {{ progress.total || '?' }} pages processed</p>
          <p class="text-[11px] text-slate-500">{{ progress.completedBatches }} batches completed &bull; {{ progress.failedBatches }} failed &bull; {{ progress.uploadedBatches }}/{{ progress.totalBatches }} uploaded</p>
          <p class="text-[11px] text-slate-500">{{ progress.label }}</p>
          <button @click="cancelRequested = true" :disabled="cancelRequested"
                  class="px-4 py-2 rounded-xl border border-slate-300 text-slate-700 font-bold text-xs cursor-pointer disabled:opacity-50">
            {{ cancelRequested ? 'Stopping after this batch...' : 'Stop' }}
          </button>
        </div>
      </div>

      <!-- STAGE 3: REVIEW -->
      <template v-else>
        <div v-if="scanErrors.length" class="px-4 py-2 bg-amber-50 border-b border-amber-200 text-[11px] text-amber-900 shrink-0">
          <b>{{ scanErrors.length }} batch(es) could not be read. Re-upload those pages later:</b>
          <span v-for="(e, i) in scanErrors" :key="i" class="block">&bull; {{ e }}</span>
        </div>

        <div class="flex-1 min-h-0 flex flex-col lg:flex-row">
          <!-- LIST -->
          <aside class="lg:w-72 shrink-0 border-b lg:border-b-0 lg:border-r border-slate-200 flex flex-col max-h-56 lg:max-h-none">
            <div class="p-3 border-b border-slate-200 space-y-2 bg-slate-50">
              <div class="grid grid-cols-3 gap-1.5 text-center text-[10px] font-extrabold">
                <span class="rounded-lg bg-emerald-100 text-emerald-800 py-1">{{ counts.ready }} ready</span>
                <span class="rounded-lg bg-amber-100 text-amber-800 py-1">{{ counts.review }} check</span>
                <span class="rounded-lg bg-rose-100 text-rose-800 py-1">{{ counts.error }} fix</span>
              </div>
              <select v-model="filterMode" class="w-full border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-bold bg-white">
                <option value="all">Show all ({{ drafts.length }})</option>
                <option value="attention">Needs attention only</option>
                <option value="ready">Ready only</option>
              </select>
              <p v-if="blankSkipped" class="text-[10px] text-slate-500">{{ blankSkipped }} blank page(s) skipped.</p>
            </div>
            <div class="flex-1 overflow-y-auto divide-y divide-slate-100">
              <button
                v-for="d in visibleDrafts"
                :key="d.uid"
                @click="selectedUid = d.uid"
                :class="d.uid === selectedUid ? 'bg-teal-50' : 'hover:bg-slate-50'"
                class="w-full text-left px-3 py-2.5 flex items-start gap-2 cursor-pointer"
              >
                <span :class="statusDot(d)" class="mt-1 w-2.5 h-2.5 rounded-full shrink-0"></span>
                <span class="min-w-0 flex-1">
                  <span class="block text-xs font-bold text-slate-900 truncate">
                    {{ d.data.last_name || '(no last name)' }}, {{ d.data.first_name || '(no first name)' }}
                  </span>
                  <span class="block text-[10px] text-slate-500 truncate">p.{{ d.page }} &bull; {{ d.source }}</span>
                </span>
                <span v-if="d.include" class="text-[10px] font-extrabold text-teal-700">✓</span>
              </button>
              <p v-if="visibleDrafts.length === 0" class="p-4 text-center text-xs text-slate-400">Nothing to show.</p>
            </div>
          </aside>

          <!-- EDITOR + PREVIEW -->
          <div class="flex-1 min-w-0 min-h-0 flex flex-col xl:flex-row">
            <section v-if="sel" class="flex-1 min-w-0 overflow-y-auto p-4 space-y-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                  <button @click="step(-1)" class="px-2.5 py-1.5 rounded-lg border border-slate-300 text-xs font-bold cursor-pointer">&larr; Prev</button>
                  <button @click="step(1)" class="px-2.5 py-1.5 rounded-lg border border-slate-300 text-xs font-bold cursor-pointer">Next &rarr;</button>
                  <span class="text-[11px] font-bold text-slate-500">Page {{ sel.page }} &bull; {{ sel.source }}</span>
                </div>
                <label class="inline-flex items-center gap-2 text-xs font-extrabold px-3 py-1.5 rounded-lg border"
                       :class="statusOf(sel) === 'error' ? 'border-rose-200 bg-rose-50 text-rose-400' : 'border-teal-300 bg-teal-50 text-teal-900 cursor-pointer'">
                  <input type="checkbox" v-model="sel.include" :disabled="statusOf(sel) === 'error'" class="rounded text-teal-600" />
                  Verified against scan &mdash; include
                </label>
              </div>

              <div v-if="sel.issues.length" class="rounded-xl border border-slate-200 divide-y divide-slate-100 text-xs overflow-hidden">
                <div v-for="(iss, i) in sel.issues" :key="i"
                     :class="iss.level === 'error' ? 'bg-rose-50 text-rose-800' : 'bg-amber-50 text-amber-900'"
                     class="px-3 py-1.5 flex gap-2">
                  <b class="shrink-0">{{ iss.level === 'error' ? 'Fix' : 'Check' }} &middot; {{ labelOf(iss.field) }}:</b>
                  <span>{{ iss.message }}</span>
                </div>
              </div>
              <div v-else class="rounded-xl border border-emerald-200 bg-emerald-50 text-emerald-800 text-xs px-3 py-2 font-bold">
                No problems detected. Still compare a few fields with the scan before including.
              </div>

              <div v-for="g in fieldGroups" :key="g.title" class="rounded-xl border border-slate-200 p-3">
                <p class="text-[11px] font-extrabold uppercase tracking-wider text-slate-500 mb-2">{{ g.title }}</p>
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-2.5">
                  <div v-for="f in g.fields" :key="f.key" :class="f.wide ? 'col-span-2' : ''">
                    <label class="block text-[11px] font-bold text-slate-600 mb-0.5">{{ f.label }}</label>
                    <select
                      v-if="f.options"
                      :value="sel.data[f.key]"
                      @change="onEdit(sel, f.key, evVal($event), false)"
                      :class="fieldClass(sel, f.key)"
                      class="w-full border rounded-lg px-2.5 py-1.5 text-xs bg-white"
                    >
                      <option value="">&mdash;</option>
                      <option v-for="o in f.options" :key="o" :value="o">{{ o }}</option>
                    </select>
                    <input
                      v-else
                      :type="f.type || 'text'"
                      :value="sel.data[f.key]"
                      :readonly="f.readonly"
                      @input="onEdit(sel, f.key, evVal($event), !f.type)"
                      :class="[fieldClass(sel, f.key), f.readonly ? 'bg-slate-100' : 'bg-white', f.mono ? 'font-mono' : '']"
                      class="w-full border rounded-lg px-2.5 py-1.5 text-xs"
                    />
                  </div>
                </div>
              </div>
            </section>
            <section v-else class="flex-1 flex items-center justify-center text-xs text-slate-400">Select a form from the list.</section>

            <!-- Scan preview -->
            <section v-if="sel" class="xl:w-[42%] shrink-0 border-t xl:border-t-0 xl:border-l border-slate-200 bg-slate-100 flex flex-col min-h-[340px]">
              <div class="px-3 py-1.5 bg-slate-200 text-[11px] font-bold text-slate-700 flex items-center justify-between">
                <span>Scanned page {{ sel.page }}</span>
                <a :href="previewSrc(sel)" target="_blank" class="text-teal-800 underline">Open in new tab</a>
              </div>
              <iframe v-if="sel.preview.kind === 'pdf'" :key="sel.uid" :src="previewSrc(sel)" class="flex-1 w-full bg-white"></iframe>
              <div v-else class="flex-1 overflow-auto bg-white">
                <img :src="sel.preview.url" class="w-full" alt="Scanned form" />
              </div>
            </section>
          </div>
        </div>

        <!-- Footer -->
        <div class="shrink-0 border-t border-slate-200 bg-slate-50 px-4 py-3 flex flex-wrap items-center justify-between gap-2">
          <div class="flex items-center gap-2">
            <button @click="includeAllReady" class="px-3 py-2 rounded-xl border border-slate-300 bg-white text-xs font-bold cursor-pointer">Tick all &ldquo;ready&rdquo;</button>
            <button @click="restart" class="px-3 py-2 rounded-xl border border-slate-300 bg-white text-xs font-bold cursor-pointer">Upload more files</button>
          </div>
          <button
            @click="saveApproved"
            :disabled="saving || counts.selected === 0"
            class="px-5 py-2.5 rounded-xl bg-teal-700 hover:bg-teal-800 text-white font-extrabold text-xs cursor-pointer disabled:opacity-40"
          >
            {{ saving ? 'Saving...' : `Save ${counts.selected} approved beneficiar${counts.selected === 1 ? 'y' : 'ies'}` }}
          </button>
        </div>
      </template>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, reactive, computed, watch, onBeforeUnmount } from 'vue'
import Swal from 'sweetalert2'
import { PDFDocument } from 'pdf-lib'
import { api } from '../stores/auth'

const props = defineProps<{ modelValue: boolean; project: any | null }>()
const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void
  (e: 'saved', payload: { saved: number }): void
}>()

interface Issue { field: string; level: 'error' | 'warn'; message: string }
interface Draft {
  uid: string
  source: string
  page: number
  form_code: string
  include: boolean
  data: Record<string, any>
  issues: Issue[]
  preview: { kind: 'pdf' | 'image'; url: string; page: number }
}
interface Job {
  clientKey: string
  blob: Blob
  fileName: string
  source: string
  offset: number
  count: number
  kind: 'pdf' | 'image'
  url: string
}
interface FieldDef {
  key: string
  label: string
  type?: string
  options?: string[]
  wide?: boolean
  readonly?: boolean
  mono?: boolean
}

const BATCH_PAGES = 5
const UPLOAD_CONCURRENCY = 3

const ID_TYPES = ['NATIONAL ID', "VOTER'S ID", 'SENIOR ID', 'BARANGAY ID', "DRIVER'S LICENSE", 'PHILHEALTH', 'POSTAL ID', 'UMID', 'OTHERS']

const fieldGroups: { title: string; fields: FieldDef[] }[] = [
  {
    title: 'Name',
    fields: [
      { key: 'last_name', label: 'Last Name' },
      { key: 'first_name', label: 'First Name' },
      { key: 'middle_name', label: 'Middle Name' },
      { key: 'extension_name', label: 'Extension' },
    ],
  },
  {
    title: 'Personal',
    fields: [
      { key: 'birthdate', label: 'Birthdate', type: 'date' },
      { key: 'age', label: 'Age (auto)', readonly: true, type: 'text', mono: true },
      { key: 'sex', label: 'Sex', options: ['MALE', 'FEMALE'] },
      { key: 'civil_status', label: 'Civil Status', options: ['SINGLE', 'MARRIED', 'WIDOW', 'SEPARATED'] },
      { key: 'occupation', label: 'Occupation' },
      { key: 'avg_monthly_income', label: 'Avg. Monthly Income', type: 'number', mono: true },
    ],
  },
  {
    title: 'Address',
    fields: [
      { key: 'barangay', label: 'Barangay' },
      { key: 'city_municipality', label: 'City / Municipality' },
      { key: 'province', label: 'Province' },
      { key: 'district', label: 'District' },
    ],
  },
  {
    title: 'ID & Contact',
    fields: [
      { key: 'id_type', label: 'Type of ID', options: ID_TYPES },
      { key: 'id_number', label: 'ID Number', mono: true },
      { key: 'contact_number', label: 'Contact No.', type: 'tel', mono: true },
      { key: 'epayment_account', label: 'E-payment / Account No.', type: 'tel', mono: true },
    ],
  },
  {
    title: 'Program',
    fields: [
      { key: 'beneficiary_type', label: 'Type of Beneficiary', options: ['UNDEREMPLOYED', 'SELF-EMPLOYED', 'DISPLACED', 'OTHERS', 'TUPAD'] },
      { key: 'is_4ps', label: '4Ps Beneficiary', options: ['YES', 'NO'] },
      { key: 'exited_4ps', label: '4Ps Exited', options: ['YES', 'NO', 'N/A'] },
      { key: 'interested_wage_employment', label: 'Interested in Wage/Self-Employment', options: ['YES', 'NO'] },
      { key: 'dependent_name', label: 'Name of 1 Dependent', wide: true },
      { key: 'skills_training', label: 'Skills Training Needed', wide: true },
    ],
  },
]

const labelMap: Record<string, string> = { _form: 'Form code', _note: 'Reader note', target: 'Project target' }
fieldGroups.forEach((g) => g.fields.forEach((f) => (labelMap[f.key] = f.label)))
const labelOf = (key: string) => labelMap[key] || key

// ---- state ----
const stage = ref<'upload' | 'scanning' | 'review'>('upload')
const files = ref<File[]>([])
const dragOver = ref(false)
const progress = reactive({ done: 0, total: 0, label: '', uploadedBatches: 0, totalBatches: 0, completedBatches: 0, failedBatches: 0 })
const scanErrors = ref<string[]>([])
const cancelRequested = ref(false)
const drafts = ref<Draft[]>([])
const selectedUid = ref<string | null>(null)
const filterMode = ref<'all' | 'attention' | 'ready'>('all')
const saving = ref(false)
const blankSkipped = ref(0)
const activeBatchId = ref<number | null>(null)
const batchProjectId = ref<number | null>(null)
const closeRequested = ref(false)
let objectUrls: string[] = []

// ---- helpers ----
const evVal = (e: Event) => (e.target as HTMLInputElement | HTMLSelectElement).value
const makeUid = () => `d${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`
const isPdf = (f: File) => f.type === 'application/pdf' || /\.pdf$/i.test(f.name)

const calcAge = (iso: string): string => {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '')
  if (!m) return ''
  const b = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]))
  const t = new Date()
  let a = t.getFullYear() - b.getFullYear()
  const md = t.getMonth() - b.getMonth()
  if (md < 0 || (md === 0 && t.getDate() < b.getDate())) a--
  return a >= 0 && a < 130 ? String(a) : ''
}

const statusOf = (d: Draft): 'error' | 'review' | 'ready' =>
  d.issues.some((i) => i.level === 'error') ? 'error' : d.issues.length ? 'review' : 'ready'

const statusDot = (d: Draft) => {
  const s = statusOf(d)
  return s === 'error' ? 'bg-rose-500' : s === 'review' ? 'bg-amber-400' : 'bg-emerald-500'
}

const issueFor = (d: Draft, key: string) => {
  const list = d.issues.filter((i) => i.field === key)
  if (list.some((i) => i.level === 'error')) return 'error'
  if (list.length) return 'warn'
  return ''
}
const fieldClass = (d: Draft, key: string) => {
  const s = issueFor(d, key)
  return s === 'error'
    ? 'border-rose-400 ring-2 ring-rose-200'
    : s === 'warn'
      ? 'border-amber-400 ring-2 ring-amber-200'
      : 'border-slate-300'
}

const previewSrc = (d: Draft) =>
  d.preview.kind === 'pdf' ? `${d.preview.url}#page=${d.preview.page}&view=FitH&toolbar=0&navpanes=0` : d.preview.url

// ---- computed ----
const sel = computed(() => drafts.value.find((d) => d.uid === selectedUid.value) || null)

const visibleDrafts = computed(() =>
  drafts.value.filter((d) => {
    const s = statusOf(d)
    if (filterMode.value === 'attention') return s !== 'ready'
    if (filterMode.value === 'ready') return s === 'ready'
    return true
  })
)

const counts = computed(() => {
  let ready = 0, review = 0, error = 0, selected = 0
  for (const d of drafts.value) {
    const s = statusOf(d)
    if (s === 'ready') ready++
    else if (s === 'review') review++
    else error++
    if (d.include && s !== 'error') selected++
  }
  return { ready, review, error, selected }
})

// ---- upload handling ----
const addFiles = (list: FileList | File[]) => {
  const ok = Array.from(list).filter((f) => isPdf(f) || /\.(jpe?g|png)$/i.test(f.name))
  files.value = [...files.value, ...ok]
}
const onFilesPicked = (e: Event) => {
  const input = e.target as HTMLInputElement
  if (input.files) addFiles(input.files)
  input.value = ''
}
const onDrop = (e: DragEvent) => {
  dragOver.value = false
  if (e.dataTransfer?.files) addFiles(e.dataTransfer.files)
}

const splitPdf = async (file: File): Promise<Job[]> => {
  const src = await PDFDocument.load(await file.arrayBuffer(), { ignoreEncryption: true })
  const total = src.getPageCount()
  const base = file.name.replace(/\.pdf$/i, '')
  const jobs: Job[] = []
  for (let i = 0; i < total; i += BATCH_PAGES) {
    const out = await PDFDocument.create()
    const idx = Array.from({ length: Math.min(BATCH_PAGES, total - i) }, (_, k) => i + k)
    const pages = await out.copyPages(src, idx)
    pages.forEach((p) => out.addPage(p))
    const bytes = await out.save()
    jobs.push({
      clientKey: makeUid(),
      blob: new Blob([bytes as unknown as BlobPart], { type: 'application/pdf' }),
      fileName: `${base}_p${i + 1}-${i + idx.length}.pdf`,
      source: file.name,
      offset: i,
      count: idx.length,
      kind: 'pdf',
      url: '',
    })
  }
  return jobs
}

const sleep = (ms: number) => new Promise((resolve) => window.setTimeout(resolve, ms))

const uploadJob = async (job: Job, batchId: number) => {
  let lastError: any = null

  // The client_key makes a retried upload idempotent on the Laravel endpoint.
  for (let attempt = 0; attempt < 2; attempt++) {
    const fd = new FormData()
    fd.append('scan_file', job.blob, job.fileName)
    fd.append('client_key', job.clientKey)
    fd.append('source_name', job.source)
    fd.append('page_offset', String(job.offset))
    fd.append('page_count', String(job.count))

    try {
      return await api.post(
        `/projects/${props.project.id}/scan-forms/batches/${batchId}/pages`,
        fd,
        { headers: { 'Content-Type': 'multipart/form-data' }, timeout: 180000 }
      )
    } catch (error: any) {
      lastError = error
      const status = error.response?.status
      if (status && status >= 400 && status < 500 && status !== 429) break
      if (attempt === 0) await sleep(1500)
    }
  }

  throw lastError
}

const toDraft = (f: any, job: Job): Draft => ({
  uid: makeUid(),
  source: job.source,
  page: f.page,
  form_code: f.form_code || '',
  include: (f.issues || []).length === 0,
  data: { ...(f.data || {}) },
  issues: f.issues || [],
  preview: { kind: job.kind, url: job.url, page: Math.max(1, f.page - job.offset) },
})

const applyBatchResults = (responseData: any, jobs: Job[], failedUploadPages: number) => {
  const jobMap = new Map(jobs.map((job) => [job.clientKey, job]))
  blankSkipped.value = Number(responseData.blank_pages || 0)

  for (const pageResult of responseData.results || []) {
    if (pageResult.status === 'failed') {
      scanErrors.value.push(
        `${pageResult.source_name} pages ${Number(pageResult.page_offset) + 1}-${Number(pageResult.page_offset) + Number(pageResult.page_count)}: ${pageResult.error_message || 'OCR batch failed after automatic retries.'}`
      )
      continue
    }

    const job = jobMap.get(pageResult.client_key)
    if (!job) continue

    for (const form of pageResult.forms || []) {
      drafts.value.push(toDraft(form, job))
    }
  }

  progress.done = Math.min(
    progress.total,
    Number(responseData.processed_pages || 0) + Number(failedUploadPages || 0)
  )
  progress.completedBatches = Number(responseData.completed_batches || 0)
  progress.failedBatches = Number(responseData.failed_batches || 0)
}

const startScan = async () => {
  if (!props.project || files.value.length === 0) return

  // A previous review session may still have temporary server-side OCR data.
  if (activeBatchId.value && batchProjectId.value) {
    const oldId = activeBatchId.value
    const oldProjectId = batchProjectId.value
    activeBatchId.value = null
    batchProjectId.value = null
    void api.delete(`/projects/${oldProjectId}/scan-forms/batches/${oldId}`).catch(() => {})
  }
  objectUrls.forEach((url) => URL.revokeObjectURL(url))
  objectUrls = []

  stage.value = 'scanning'
  cancelRequested.value = false
  closeRequested.value = false
  scanErrors.value = []
  blankSkipped.value = 0
  drafts.value = []
  progress.done = 0
  progress.total = 0
  progress.uploadedBatches = 0
  progress.totalBatches = 0
  progress.completedBatches = 0
  progress.failedBatches = 0
  progress.label = 'Preparing page batches...'

  const jobs: Job[] = []
  for (const file of files.value) {
    try {
      if (isPdf(file)) {
        jobs.push(...(await splitPdf(file)))
      } else {
        jobs.push({
          clientKey: makeUid(),
          blob: file,
          fileName: file.name,
          source: file.name,
          offset: 0,
          count: 1,
          kind: 'image',
          url: '',
        })
      }
    } catch (error) {
      scanErrors.value.push(`${file.name}: could not be opened (password-protected or damaged PDF?).`)
    }
  }

  progress.total = jobs.reduce((sum, job) => sum + job.count, 0)
  progress.totalBatches = jobs.length

  if (!jobs.length) {
    files.value = []
    stage.value = 'upload'
    if (!scanErrors.value.length) scanErrors.value.push('No readable pages were found in the selected files.')
    return
  }

  for (const job of jobs) {
    job.url = URL.createObjectURL(job.blob)
    objectUrls.push(job.url)
  }

  let failedUploadPages = 0
  let batchId: number | null = null

  try {
    progress.label = 'Creating bulk scan session...'
    const created = await api.post(`/projects/${props.project.id}/scan-forms/batches`, {
      total_pages: progress.total,
      total_batches: jobs.length,
    })
    batchId = Number(created.data.batch_id)
    activeBatchId.value = batchId
    batchProjectId.value = Number(props.project.id)

    // Upload only a small number of files at once. Actual OCR is performed by
    // Laravel queue workers, independently of these browser upload workers.
    let nextIndex = 0
    const uploadWorker = async () => {
      while (!cancelRequested.value) {
        const index = nextIndex++
        if (index >= jobs.length) return

        const job = jobs[index]
        progress.label = `Uploading ${job.source}, pages ${job.offset + 1}-${job.offset + job.count}...`
        try {
          await uploadJob(job, batchId as number)
        } catch (error: any) {
          failedUploadPages += job.count
          scanErrors.value.push(
            `${job.source} pages ${job.offset + 1}-${job.offset + job.count}: ${error.response?.data?.message || error.message || 'Upload failed.'}`
          )
        } finally {
          progress.uploadedBatches++
        }
      }
    }

    const workers = Array.from(
      { length: Math.min(UPLOAD_CONCURRENCY, jobs.length) },
      () => uploadWorker()
    )
    await Promise.all(workers)

    if (cancelRequested.value) {
      progress.label = 'Cancelling queued scan batches...'
      await api.post(`/projects/${props.project.id}/scan-forms/batches/${batchId}/cancel`)
    } else {
      progress.label = 'All uploads received. Waiting for OCR workers...'
      await api.post(`/projects/${props.project.id}/scan-forms/batches/${batchId}/complete`)
    }

    // Poll the persisted queue status. This continues even if the browser's
    // upload phase finishes quickly; Laravel workers perform the OCR work.
    let statusData: any = null
    for (let attempt = 0; attempt < 3600; attempt++) {
      const statusResponse = await api.get(
        `/projects/${props.project.id}/scan-forms/batches/${batchId}`,
        { timeout: 30000 }
      )
      statusData = statusResponse.data

      progress.done = Math.min(
        progress.total,
        Number(statusData.processed_pages || 0) + failedUploadPages
      )
      progress.uploadedBatches = Number(statusData.uploaded_batches ?? progress.uploadedBatches)
      progress.completedBatches = Number(statusData.completed_batches || 0)
      progress.failedBatches = Number(statusData.failed_batches || 0)
      progress.label = statusData.status === 'processing'
        ? 'Gemini is reading the uploaded page batches...'
        : statusData.status === 'uploading'
          ? 'Waiting for queued batches...'
          : `Scan status: ${statusData.status}`

      if (['completed', 'partial', 'failed', 'cancelled'].includes(statusData.status)) break
      if (cancelRequested.value) {
        await api.post(`/projects/${props.project.id}/scan-forms/batches/${batchId}/cancel`)
      }
      await sleep(2000)
    }

    if (!statusData || !['completed', 'partial', 'failed', 'cancelled'].includes(statusData.status)) {
      scanErrors.value.push('The scan is still processing. Do not delete the scan session; check the queue worker and reopen the scanner to check the status.')
    } else {
      applyBatchResults(statusData, jobs, failedUploadPages)
      if (statusData.status === 'failed') {
        scanErrors.value.push('All uploaded page batches failed. Check storage, the Laravel log, and the queue worker.')
      }
    }
  } catch (error: any) {
    scanErrors.value.push(error.response?.data?.message || error.message || 'Could not start the bulk scan.')
  }

  files.value = []

  if (closeRequested.value) {
    cleanup()
    emit('update:modelValue', false)
    return
  }

  if (drafts.value.length) {
    stage.value = 'review'
    const first = drafts.value.find((draft) => statusOf(draft) !== 'ready') || drafts.value[0]
    selectedUid.value = first.uid
  } else {
    stage.value = 'upload'
    if (!scanErrors.value.length) scanErrors.value.push('No filled forms were found in the uploaded file(s).')
  }
}

// ---- review actions ----
const onEdit = (d: Draft, key: string, raw: string, upper: boolean) => {
  d.data[key] = upper ? raw.toUpperCase() : raw
  d.issues = d.issues.filter((i) => i.field !== key)
  if (key === 'birthdate') {
    d.data.age = calcAge(raw)
    d.issues = d.issues.filter((i) => i.field !== 'age')
  }
}

const step = (dir: number) => {
  const list = visibleDrafts.value
  if (!list.length) return
  const i = list.findIndex((d) => d.uid === selectedUid.value)
  const next = list[(i + dir + list.length) % list.length]
  selectedUid.value = next.uid
}

const includeAllReady = () => {
  drafts.value.forEach((d) => {
    if (statusOf(d) === 'ready') d.include = true
  })
}

const saveApproved = async () => {
  if (!props.project) return
  const chosen = drafts.value.filter((d) => d.include && statusOf(d) !== 'error')
  if (!chosen.length) return

  const ok = await Swal.fire({
    title: `Save ${chosen.length} beneficiar${chosen.length === 1 ? 'y' : 'ies'}?`,
    text: 'They will be added to this project. Make sure each one was compared with its scanned form.',
    icon: 'question',
    showCancelButton: true,
    confirmButtonText: 'Save',
    confirmButtonColor: '#0d9488',
  })
  if (!ok.isConfirmed) return

  saving.value = true
  const savedUids = new Set<string>()
  const failedMap = new Map<string, Record<string, string>>()
  let fatal = ''

  try {
    for (let i = 0; i < chosen.length; i += 100) {
      const slice = chosen.slice(i, i + 100)
      const res = await api.post(`/projects/${props.project.id}/beneficiaries/bulk-store`, {
        records: slice.map((d) => ({ uid: d.uid, ...d.data })),
      })
      const failed = new Map<string, Record<string, string>>(
        (res.data.failed || []).map((f: any) => [f.uid, f.errors])
      )
      slice.forEach((d) => {
        if (failed.has(d.uid)) failedMap.set(d.uid, failed.get(d.uid) as Record<string, string>)
        else savedUids.add(d.uid)
      })
    }
  } catch (err: any) {
    fatal = err.response?.data?.message || 'Failed to save beneficiaries.'
  }

  drafts.value = drafts.value.filter((d) => !savedUids.has(d.uid))
  drafts.value.forEach((d) => {
    const errs = failedMap.get(d.uid)
    if (errs) {
      d.include = false
      d.issues = Object.entries(errs).map(([field, message]) => ({
        field: field.replace(/^records\.\d+\./, ''),
        level: 'error' as const,
        message: String(message),
      }))
    }
  })
  saving.value = false

  if (savedUids.size) emit('saved', { saved: savedUids.size })

  if (fatal) {
    Swal.fire('Save Failed', fatal, 'error')
  } else if (failedMap.size) {
    Swal.fire('Partly saved', `${savedUids.size} saved. ${failedMap.size} need fixing; they are marked in red.`, 'warning')
  }

  if (drafts.value.length === 0) {
    cleanup()
    emit('update:modelValue', false)
  } else if (!drafts.value.some((d) => d.uid === selectedUid.value)) {
    selectedUid.value = drafts.value[0].uid
  }
}

// ---- lifecycle ----
const cleanup = () => {
  objectUrls.forEach((u) => URL.revokeObjectURL(u))
  objectUrls = []

  const oldBatchId = activeBatchId.value
  const oldProjectId = batchProjectId.value
  activeBatchId.value = null
  batchProjectId.value = null
  if (oldBatchId && oldProjectId) {
    // Temporary OCR results and source files are removed when the review session
    // is closed or all approved records have been saved.
    void api.delete(`/projects/${oldProjectId}/scan-forms/batches/${oldBatchId}`).catch(() => {})
  }

  drafts.value = []
  files.value = []
  scanErrors.value = []
  selectedUid.value = null
  stage.value = 'upload'
  filterMode.value = 'all'
  blankSkipped.value = 0
  closeRequested.value = false
}

const restart = () => {
  stage.value = 'upload'
}

const requestClose = async () => {
  if (stage.value === 'scanning') {
    closeRequested.value = true
    cancelRequested.value = true
    return
  }
  if (drafts.value.length) {
    const r = await Swal.fire({
      title: 'Discard unsaved forms?',
      text: `${drafts.value.length} scanned form(s) have not been saved.`,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonColor: '#e11d48',
      confirmButtonText: 'Discard',
    })
    if (!r.isConfirmed) return
  }
  cleanup()
  emit('update:modelValue', false)
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) cleanup()
  }
)

onBeforeUnmount(() => {
  objectUrls.forEach((u) => URL.revokeObjectURL(u))
  if (activeBatchId.value && batchProjectId.value) {
    void api.delete(`/projects/${batchProjectId.value}/scan-forms/batches/${activeBatchId.value}`).catch(() => {})
  }
})
</script>