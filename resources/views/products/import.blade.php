<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Laravel') }} - Bulk Import</title>
    
    <!-- Bootstrap CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.2/font/bootstrap-icons.css">
    
    <style>
        .upload-area {
            border: 3px dashed #dee2e6;
            border-radius: 10px;
            padding: 3rem;
            text-align: center;
            transition: all 0.3s ease;
            background: #f8f9fa;
            cursor: pointer;
        }
        .upload-area:hover {
            border-color: #0d6efd;
            background: #e7f1ff;
        }
        .upload-area.dragover {
            border-color: #0d6efd;
            background: #cfe2ff;
            transform: scale(1.02);
        }
        .upload-progress {
            margin-top: 1rem;
        }
        .upload-item {
            background: white;
            border: 1px solid #dee2e6;
            border-radius: 8px;
            padding: 1rem;
            margin-bottom: 1rem;
        }
        .summary-card {
            border-left: 4px solid #0d6efd;
        }
        .summary-item {
            padding: 0.5rem 0;
            border-bottom: 1px solid #f0f0f0;
        }
        .summary-item:last-child {
            border-bottom: none;
        }
        .badge-large {
            font-size: 1rem;
            padding: 0.5rem 1rem;
        }
    </style>
</head>
<body class="bg-light">
    <div class="container py-5">
        <div class="row mb-4">
            <div class="col-12">
                <h1 class="display-5 fw-bold mb-2">
                    <i class="bi bi-upload"></i> Bulk Import System
                </h1>
                <p class="text-muted">Import products via CSV and upload images with chunked/resumable uploads</p>
            </div>
        </div>

        <!-- CSV Import Section -->
        <div class="row mb-5">
            <div class="col-12">
                <div class="card shadow-sm">
                    <div class="card-header bg-primary text-white">
                        <h4 class="mb-0"><i class="bi bi-file-earmark-spreadsheet"></i> CSV Product Import</h4>
                    </div>
                    <div class="card-body">
                        <form id="csvForm" method="POST" enctype="multipart/form-data" action="{{ route('products.import.submit') }}">
                            @csrf
                            <div class="upload-area" id="csvUploadArea">
                                <i class="bi bi-cloud-upload display-1 text-primary mb-3"></i>
                                <h5>Drag & Drop CSV File Here</h5>
                                <p class="text-muted mb-3">or click to browse</p>
                                <input type="file" name="csv" id="csvFile" accept=".csv,.txt" class="d-none" required>
                                <button type="button" class="btn btn-primary" onclick="document.getElementById('csvFile').click()">
                                    <i class="bi bi-folder2-open"></i> Choose File
                                </button>
                                <div id="csvFileName" class="mt-3 fw-bold"></div>
                            </div>
                            <div class="mt-3">
                                <button type="submit" class="btn btn-success btn-lg w-100" id="csvSubmitBtn" disabled>
                                    <i class="bi bi-upload"></i> Import CSV
                                </button>
                            </div>
                        </form>

                        @if(session('summary'))
                        <div class="alert alert-success mt-4 summary-card">
                            <h5 class="fw-bold mb-3"><i class="bi bi-check-circle"></i> Import Summary</h5>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="summary-item">
                                        <strong>Total Rows:</strong>
                                        <span class="badge bg-secondary badge-large float-end">{{ session('summary')['total'] }}</span>
                                    </div>
                                    <div class="summary-item">
                                        <strong>Imported:</strong>
                                        <span class="badge bg-success badge-large float-end">{{ session('summary')['imported'] }}</span>
                                    </div>
                                    <div class="summary-item">
                                        <strong>Updated:</strong>
                                        <span class="badge bg-info badge-large float-end">{{ session('summary')['updated'] }}</span>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="summary-item">
                                        <strong>Invalid:</strong>
                                        <span class="badge bg-danger badge-large float-end">{{ session('summary')['invalid'] }}</span>
                                    </div>
                                    <div class="summary-item">
                                        <strong>Duplicates:</strong>
                                        <span class="badge bg-warning badge-large float-end">{{ session('summary')['duplicates'] }}</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        @endif

                        @if(session('error'))
                        <div class="alert alert-danger mt-4">
                            <i class="bi bi-exclamation-triangle"></i> {{ session('error') }}
                        </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <!-- Image Upload Section -->
        <div class="row">
            <div class="col-12">
                <div class="card shadow-sm">
                    <div class="card-header bg-success text-white">
                        <h4 class="mb-0"><i class="bi bi-images"></i> Chunked Image Upload</h4>
                    </div>
                    <div class="card-body">
                        <div class="upload-area" id="imageUploadArea">
                            <i class="bi bi-cloud-upload display-1 text-success mb-3"></i>
                            <h5>Drag & Drop Images Here</h5>
                            <p class="text-muted mb-3">or click to browse</p>
                            <input type="file" id="imageFile" accept="image/*" multiple class="d-none">
                            <button type="button" class="btn btn-success" onclick="document.getElementById('imageFile').click()">
                                <i class="bi bi-folder2-open"></i> Choose Images
                            </button>
                        </div>

                        <div id="uploadList" class="mt-4"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Bootstrap JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
    
    <script>
        const CHUNK_SIZE = 1024 * 1024; // 1MB chunks
        const uploads = new Map();

        // CSV Upload Handling
        const csvUploadArea = document.getElementById('csvUploadArea');
        const csvFile = document.getElementById('csvFile');
        const csvFileName = document.getElementById('csvFileName');
        const csvSubmitBtn = document.getElementById('csvSubmitBtn');

        csvUploadArea.addEventListener('click', () => csvFile.click());
        csvUploadArea.addEventListener('dragover', (e) => {
            e.preventDefault();
            csvUploadArea.classList.add('dragover');
        });
        csvUploadArea.addEventListener('dragleave', () => {
            csvUploadArea.classList.remove('dragover');
        });
        csvUploadArea.addEventListener('drop', (e) => {
            e.preventDefault();
            csvUploadArea.classList.remove('dragover');
            if (e.dataTransfer.files.length > 0) {
                csvFile.files = e.dataTransfer.files;
                handleCsvFileSelect();
            }
        });

        csvFile.addEventListener('change', handleCsvFileSelect);

        function handleCsvFileSelect() {
            if (csvFile.files.length > 0) {
                csvFileName.textContent = csvFile.files[0].name;
                csvSubmitBtn.disabled = false;
            }
        }

        // Image Upload Handling
        const imageUploadArea = document.getElementById('imageUploadArea');
        const imageFile = document.getElementById('imageFile');

        imageUploadArea.addEventListener('click', () => imageFile.click());
        imageUploadArea.addEventListener('dragover', (e) => {
            e.preventDefault();
            imageUploadArea.classList.add('dragover');
        });
        imageUploadArea.addEventListener('dragleave', () => {
            imageUploadArea.classList.remove('dragover');
        });
        imageUploadArea.addEventListener('drop', (e) => {
            e.preventDefault();
            imageUploadArea.classList.remove('dragover');
            if (e.dataTransfer.files.length > 0) {
                Array.from(e.dataTransfer.files).forEach(file => {
                    if (file.type.startsWith('image/')) {
                        handleImageUpload(file);
                    }
                });
            }
        });

        imageFile.addEventListener('change', (e) => {
            Array.from(e.target.files).forEach(file => {
                handleImageUpload(file);
            });
        });

        async function handleImageUpload(file) {
            const uuid = crypto.randomUUID();
            const totalChunks = Math.ceil(file.size / CHUNK_SIZE);
            
            // Calculate SHA-256 checksum
            const checksum = await calculateSHA256(file);

            // Create upload item UI
            const uploadItem = createUploadItem(uuid, file.name, file.size, totalChunks);
            document.getElementById('uploadList').appendChild(uploadItem);

            const uploadData = {
                uuid,
                filename: file.name,
                fileSize: file.size,
                totalChunks,
                checksum,
                receivedChunks: 0,
                completed: false,
            };
            uploads.set(uuid, uploadData);

            // Upload chunks
            for (let i = 0; i < totalChunks; i++) {
                const start = i * CHUNK_SIZE;
                const end = Math.min(start + CHUNK_SIZE, file.size);
                const chunk = file.slice(start, end);

                const formData = new FormData();
                formData.append('uuid', uuid);
                formData.append('chunk_index', i);
                formData.append('total_chunks', totalChunks);
                formData.append('filename', file.name);
                formData.append('checksum', checksum);
                // Append blob as file with filename so Laravel recognizes it
                formData.append('chunk', chunk, `chunk_${i}_${file.name}`);

                try {
                    const response = await fetch('/upload/chunk', {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        },
                        body: formData,
                    });

                    const result = await response.json();
                    if (result.status === 'ok') {
                        uploadData.receivedChunks = result.upload.received_chunks;
                        updateUploadProgress(uuid, result.upload.received_chunks, totalChunks);
                        
                        if (result.upload.completed) {
                            uploadData.completed = true;
                            markUploadComplete(uuid);
                        }
                    } else {
                        throw new Error(result.message || 'Upload failed');
                    }
                } catch (error) {
                    console.error(`Error uploading chunk ${i}:`, error);
                    markUploadError(uuid, error.message);
                    break;
                }
            }
        }

        async function calculateSHA256(file) {
            const buffer = await file.arrayBuffer();
            const hashBuffer = await crypto.subtle.digest('SHA-256', buffer);
            const hashArray = Array.from(new Uint8Array(hashBuffer));
            return hashArray.map(b => b.toString(16).padStart(2, '0')).join('');
        }

        function createUploadItem(uuid, filename, fileSize, totalChunks) {
            const div = document.createElement('div');
            div.className = 'upload-item';
            div.id = `upload-${uuid}`;
            div.innerHTML = `
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <strong><i class="bi bi-file-image"></i> ${filename}</strong>
                        <small class="text-muted d-block">${formatFileSize(fileSize)}</small>
                    </div>
                    <span class="badge bg-secondary" id="status-${uuid}">Preparing...</span>
                </div>
                <div class="progress upload-progress" style="height: 25px;">
                    <div class="progress-bar progress-bar-striped progress-bar-animated" 
                         id="progress-${uuid}" 
                         role="progressbar" 
                         style="width: 0%">
                        0%
                    </div>
                </div>
            `;
            return div;
        }

        function updateUploadProgress(uuid, receivedChunks, totalChunks) {
            const progress = (receivedChunks / totalChunks) * 100;
            const progressBar = document.getElementById(`progress-${uuid}`);
            const statusBadge = document.getElementById(`status-${uuid}`);
            
            if (progressBar) {
                progressBar.style.width = `${progress}%`;
                progressBar.textContent = `${Math.round(progress)}%`;
            }
            
            if (statusBadge) {
                statusBadge.textContent = `Uploading... ${receivedChunks}/${totalChunks}`;
                statusBadge.className = 'badge bg-info';
            }
        }

        function markUploadComplete(uuid) {
            const statusBadge = document.getElementById(`status-${uuid}`);
            const progressBar = document.getElementById(`progress-${uuid}`);
            
            if (statusBadge) {
                statusBadge.textContent = 'Completed';
                statusBadge.className = 'badge bg-success';
            }
            
            if (progressBar) {
                progressBar.classList.remove('progress-bar-animated');
                progressBar.className = 'progress-bar bg-success';
            }
        }

        function markUploadError(uuid, message) {
            const statusBadge = document.getElementById(`status-${uuid}`);
            const progressBar = document.getElementById(`progress-${uuid}`);
            
            if (statusBadge) {
                statusBadge.textContent = 'Error';
                statusBadge.className = 'badge bg-danger';
            }
            
            if (progressBar) {
                progressBar.classList.remove('progress-bar-animated');
                progressBar.className = 'progress-bar bg-danger';
            }
        }

        function formatFileSize(bytes) {
            if (bytes === 0) return '0 Bytes';
            const k = 1024;
            const sizes = ['Bytes', 'KB', 'MB', 'GB'];
            const i = Math.floor(Math.log(bytes) / Math.log(k));
            return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
        }
    </script>
</body>
</html>
