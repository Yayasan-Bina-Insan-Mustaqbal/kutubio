import { createWorker } from 'tesseract.js';

const OCR_LANGUAGE = 'ind+eng';
const OCR_MAX_WIDTH = 1800;
const TITLE_REGION_RATIO = 0.45;

let workerPromise = null;
let activeJob = 0;
let progressHandler = null;

const statusElement = () => document.getElementById('coverOcrStatus');

const setStatus = (message, tone = 'muted') => {
    const element = statusElement();
    if (!element) {
        return;
    }

    element.textContent = message;
    element.dataset.tone = tone;
};

const getWorker = () => {
    if (!workerPromise) {
        setStatus('Memuat mesin OCR…', 'busy');
        workerPromise = createWorker(
            OCR_LANGUAGE,
            1,
            {
                logger: (message) => {
                    if (typeof progressHandler === 'function') {
                        progressHandler(message);
                    }
                },
            },
            {
                preserve_interword_spaces: '1',
                user_defined_dpi: '300',
            },
        ).catch((error) => {
            workerPromise = null;
            throw error;
        });
    }

    return workerPromise;
};

const preprocessImage = async (file) => {
    const bitmap = await createImageBitmap(file);

    try {
        const scale = Math.min(2, Math.max(1, OCR_MAX_WIDTH / Math.max(1, bitmap.width)));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(bitmap.width * scale);
        canvas.height = Math.round(bitmap.height * scale);

        const context = canvas.getContext('2d', { willReadFrequently: true });

        if (!context) {
            return file;
        }

        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

        const imageData = context.getImageData(0, 0, canvas.width, canvas.height);
        const pixels = imageData.data;

        for (let index = 0; index < pixels.length; index += 4) {
            const gray = 0.299 * pixels[index] + 0.587 * pixels[index + 1] + 0.114 * pixels[index + 2];
            const contrasted = Math.min(255, Math.max(0, (gray - 128) * 1.35 + 128));

            pixels[index] = contrasted;
            pixels[index + 1] = contrasted;
            pixels[index + 2] = contrasted;
        }

        context.putImageData(imageData, 0, 0);

        return canvas;
    } finally {
        bitmap.close?.();
    }
};

const isShortLowConfidenceWord = (word) => {
    const clean = word.text.replace(/[^\p{L}\p{N}]/gu, '');

    if (clean === '' || clean.length > 2) {
        return false;
    }

    const threshold = /^\p{N}+$/u.test(clean) ? 80 : 60;

    return word.confidence > 0 && word.confidence < threshold;
};

const wordsToText = (line) => {
    const words = (line?.words ?? [])
        .map((word) => ({
            text: (word?.text ?? '').trim(),
            confidence: Number(word?.confidence ?? 0),
        }))
        .filter((word) => word.text !== '');

    if (words.length === 0) {
        return (line?.text ?? '').trim();
    }

    let start = 0;
    let end = words.length;

    while (start < end - 1 && isShortLowConfidenceWord(words[start])) {
        start += 1;
    }

    while (end - 1 > start && isShortLowConfidenceWord(words[end - 1])) {
        end -= 1;
    }

    return words
        .slice(start, end)
        .map((word) => word.text)
        .join(' ')
        .trim();
};

const extractLines = (data) => {
    const blocks = Array.isArray(data?.blocks) ? data.blocks : null;

    if (!blocks) {
        return (data?.text ?? '').trim();
    }

    const lines = [];

    for (const block of blocks) {
        for (const paragraph of block?.paragraphs ?? []) {
            for (const line of paragraph?.lines ?? []) {
                const text = wordsToText(line);

                if (text === '') {
                    continue;
                }

                const confidence = Number(line?.confidence ?? 0);
                const height = Number(line?.bbox?.y1 ?? 0) - Number(line?.bbox?.y0 ?? 0);

                if (confidence > 0 && confidence < 30) {
                    continue;
                }

                if (height > 0 && height < 8) {
                    continue;
                }

                lines.push(text);
            }
        }
    }

    return lines.join('\n');
};

const mergeLines = (primary, extra) => {
    const seen = new Set();
    const merged = [];

    for (const line of [...primary, ...extra]) {
        const normalized = line.trim();

        if (normalized === '') {
            continue;
        }

        const key = normalized.toLowerCase();

        if (seen.has(key)) {
            continue;
        }

        seen.add(key);
        merged.push(normalized);
    }

    return merged;
};

const recognizeTitleRegion = async (worker, image) => {
    if (!image || typeof image.width !== 'number' || typeof image.height !== 'number') {
        return [];
    }

    try {
        await worker.setParameters({ tessedit_pageseg_mode: '6' });

        const { data } = await worker.recognize(
            image,
            {
                rectangle: {
                    left: 0,
                    top: 0,
                    width: image.width,
                    height: Math.max(1, Math.round(image.height * TITLE_REGION_RATIO)),
                },
            },
            { blocks: true },
        );

        return extractLines(data).split('\n').map((line) => line.trim()).filter(Boolean);
    } catch (error) {
        console.warn('Title OCR pass failed.', error);

        return [];
    } finally {
        try {
            await worker.setParameters({ tessedit_pageseg_mode: '3' });
        } catch {
            // Ignore restore failures; the next job will retry.
        }
    }
};

export async function recognizeCover(file) {
    if (!file) {
        return;
    }

    const job = ++activeJob;

    try {
        setStatus('Menyiapkan gambar…', 'busy');

        const worker = await getWorker();
        const image = await preprocessImage(file).catch(() => file);

        if (job !== activeJob) {
            return;
        }

        progressHandler = (message) => {
            if (job !== activeJob) {
                return;
            }

            if (message?.status === 'recognizing text') {
                setStatus(`Membaca teks… ${Math.round((message.progress ?? 0) * 100)}%`, 'busy');
            }
        };

        const { data } = await worker.recognize(image, {}, { blocks: true });

        if (job !== activeJob) {
            return;
        }

        let lines = extractLines(data)
            .split('\n')
            .map((line) => line.trim())
            .filter(Boolean);

        setStatus('Memeriksa area judul…', 'busy');

        const titleLines = await recognizeTitleRegion(worker, image);

        if (job !== activeJob) {
            return;
        }

        lines = mergeLines(lines, titleLines);

        const text = lines.join('\n');
        const confidence = Math.round(data?.confidence ?? 0);

        if (typeof window.kutubioOcrSetText === 'function') {
            window.kutubioOcrSetText(text);
        } else {
            console.warn('OCR bridge is not ready; text was not sent to Livewire.');
        }

        if (text === '') {
            setStatus('Tidak ada teks terdeteksi. Isi manual atau ulangi.', 'warn');

            return;
        }

        setStatus(
            confidence < 60
                ? `OCR selesai (${confidence}%) — kualitas rendah, coba foto ulang atau crop.`
                : `OCR selesai (${confidence}%).`,
            confidence < 60 ? 'warn' : 'ok',
        );
    } catch (error) {
        console.error('Cover OCR failed.', error);
        setStatus('OCR gagal. Isi manual atau coba lagi.', 'error');
    } finally {
        progressHandler = null;
    }
}

const handleCoverChange = (event) => {
    const input = event.target;

    if (!input || input.id !== 'coverFileInput') {
        return;
    }

    const file = input.files?.[0];

    if (file) {
        recognizeCover(file);
    }
};

const handleRetryClick = (event) => {
    const button = event.target?.closest?.('#coverOcrRetry');

    if (!button) {
        return;
    }

    const file = document.getElementById('coverFileInput')?.files?.[0];

    if (file) {
        recognizeCover(file);
    }
};

const resetStatus = () => setStatus('Menunggu cover…');

window.addEventListener('capture-reset', resetStatus);
window.addEventListener('cover-ocr-cleared', resetStatus);

document.addEventListener('change', handleCoverChange, true);
document.addEventListener('click', handleRetryClick);

window.KutubioOcr = { recognizeCover };
