{{-- The browser half of App\Filament\Support\PhotoUpload: photos made smaller before they are sent. --}}
<script>
    window.baikuPhoto = {
        // The size to draw a photo at, or null when the file can go as it is. The short side
        // is never taken below what the server accepts.
        plan({ width, height, bytes }, { maxSide, minSide, maxBytes }) {
            const long = Math.max(width, height);
            const short = Math.min(width, height);
            const scale = Math.min(1, Math.max(maxSide / long, minSide / short));
            if (scale === 1 && bytes <= maxBytes) return null;
            return { width: Math.round(width * scale), height: Math.round(height * scale) };
        },

        draw(image, { width, height }) {
            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const context = canvas.getContext('2d');
            context.imageSmoothingQuality = 'high';
            context.drawImage(image, 0, 0, width, height); // no background: transparency stays
            return canvas;
        },

        // Safari cannot write WebP and answers with a PNG, so callers go by blob.type.
        encode: (canvas, type) => new Promise((resolve) => canvas.toBlob(resolve, type, 0.9)),

        async open(file) {
            const url = URL.createObjectURL(file);
            try {
                return await new Promise((resolve, reject) => {
                    const image = new Image(); // drawn turned by its EXIF orientation
                    image.onload = () => resolve(image);
                    image.onerror = () => reject(new Error('not readable'));
                    image.src = url;
                });
            } finally {
                URL.revokeObjectURL(url);
            }
        },

        // The file to upload. A photo keeps its type when that fits in maxBytes; otherwise WebP,
        // and in a browser without WebP a smaller picture. Throws when the browser cannot read it.
        async shrink(file, limits) {
            const image = await this.open(file);
            let size = this.plan({ width: image.naturalWidth, height: image.naturalHeight, bytes: file.size }, limits);
            if (size === null) return file;

            for (let round = 0; round < 8; round++) {
                const canvas = this.draw(image, size);
                for (const type of new Set([file.type, 'image/webp'])) {
                    const blob = await this.encode(canvas, type);
                    if (blob && blob.size <= limits.maxBytes) {
                        const extension = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp' }[blob.type];
                        return new File([blob], `${file.name.replace(/\.[^.]*$/, '')}.${extension}`, { type: blob.type });
                    }
                }
                size = { width: Math.round(size.width * 0.8), height: Math.round(size.height * 0.8) };
            }
            throw new Error('photo still too large');
        },
    };

    // Called by the field (x-effect) once Filament has made its FilePond.
    window.baikuPhotoField = (field, options) => {
        const pond = window.Alpine.raw(field.pond);
        if (!pond || pond.baikuReady) return;
        pond.baikuReady = true;

        pond.setOptions({
            labelFileTypeNotAllowed: options.typeLabel,
            fileValidateTypeLabelExpectedTypes: options.typeHint,
        });

        // The tile is too narrow for a sentence; the field's own error line has room for it.
        const FAILED = [6, 8]; // FilePond's PROCESSING_ERROR and LOAD_ERROR
        pond.on('addfile', (error) => {
            if (error?.main === options.typeLabel) field.error = options.typeMessage;
        });
        pond.on('removefile', () => {
            if (!pond.getFiles().some((item) => FAILED.includes(item.status))) field.error = null;
        });

        if (!options.limits) return;

        const server = pond.server;
        const send = server.process;
        pond.setOptions({
            maxFileSize: options.originalMaxBytes, // of the chosen file; what is sent is far smaller
            server: {
                ...server,
                process: (name, file, metadata, load, error, progress, abort, ...rest) => {
                    let sending = null;
                    let stopped = false;

                    window.baikuPhoto.shrink(file, options.limits)
                        .then((small) => {
                            if (!stopped) sending = send(name, small, metadata, load, error, progress, abort, ...rest);
                        })
                        .catch(() => {
                            if (stopped) return;
                            error('unreadable');
                            field.error = options.unreadableMessage;
                        });

                    return {
                        abort: () => {
                            stopped = true;
                            sending ? sending.abort() : abort();
                        },
                    };
                },
            },
        });
    };
</script>
