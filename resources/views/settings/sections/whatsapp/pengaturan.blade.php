<div class="row g-5">
    <div class="col-12">
        <div class="card card-flush shadow-sm border-0 mb-5 mb-xl-8">
            <div class="card-header border-0 pt-5">
                <div class="card-title"><h2>Pengaturan Gateway</h2></div>
            </div>
            <div class="card-body pt-0">
                <div class="row mt-5">
                    <div class="col-md-8 mb-5 fv-row">
                        <label class="form-label fw-bold">API URL</label>
                        <input type="text" name="gowa_api_url" class="form-control" 
                               placeholder="https://wag.nams.my.id" 
                               value="{{ $settings['gowa_api_url'] ?? 'https://wag.nams.my.id' }}">
                    </div>
                    <div class="col-md-4 mb-5 fv-row">
                        <label class="form-label fw-bold">API Version</label>
                        <select name="gowa_api_version" class="form-select">
                            <option value="v9" {{ ($settings['gowa_api_version'] ?? 'v9') === 'v9' ? 'selected' : '' }}>v9 (Legacy /app)</option>
                            <option value="v10" {{ ($settings['gowa_api_version'] ?? 'v9') === 'v10' ? 'selected' : '' }}>v10 (/devices)</option>
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-5 fv-row">
                        <label class="form-label fw-bold">Device ID</label>
                        <input type="text" name="gowa_device_id" class="form-control"
                               placeholder="crm-session"
                               value="{{ $settings['gowa_device_id'] ?? 'crm-session' }}">
                        <div class="form-text">ID device di gateway (mis. crm-session / erp-damaijaya).</div>
                    </div>
                    <div class="col-md-6 mb-5 fv-row">
                        <label class="form-label fw-bold">No. WhatsApp Bisnis (Paired JID)</label>
                        <input type="text" name="gowa_paired_jid" class="form-control"
                               placeholder="628xxxxxxxxxx@s.whatsapp.net"
                               value="{{ $settings['gowa_paired_jid'] ?? '' }}">
                        <div class="form-text">Nomor WA yang terpasang ke CRM. Hanya webhook dari nomor ini yang diproses (filter lintas device).</div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6 mb-5 fv-row">
                        <label class="form-label fw-bold">Username</label>
                        <input type="text" name="gowa_username" class="form-control" 
                               placeholder="Username admin Go-WA"
                               value="{{ $settings['gowa_username'] ?? '' }}">
                    </div>
                    <div class="col-md-6 mb-5 fv-row">
                        <label class="form-label fw-bold">Password</label>
                        <input type="password" name="gowa_password" class="form-control" 
                               placeholder="Password"
                               value="{{ $settings['gowa_password'] ?? '' }}">
                    </div>
                </div>
                <div class="mb-5 fv-row">
                    <label class="form-label fw-bold">Webhook Endpoint <span class="badge badge-light-primary">Read-only</span></label>
                    <div class="input-group">
                        <input type="text" class="form-control bg-light" id="webhook_url" value="{{ url('webhook/wa') }}" readonly>
                        <button class="btn btn-light-primary" type="button" onclick="window.copyToClipboard(document.getElementById('webhook_url').value)">
                            <i class="ki-outline ki-copy fs-4"></i>
                        </button>
                    </div>
                    <div class="form-text">Set callback URL ini di aplikasi Go-WA Gateway Anda untuk menerima pesan masuk.</div>
                </div>

                <div class="separator separator-dashed my-5"></div>
                
                <div class="mb-5 fv-row">
                    <label class="form-check form-switch form-check-custom form-check-solid">
                        <input class="form-check-input" type="checkbox" name="webhook_forward_enabled" value="1" {{ ($settings['webhook_forward_enabled'] ?? '0') == '1' ? 'checked' : '' }}>
                        <span class="form-check-label fw-bold text-gray-800">Aktifkan Webhook Forwarder (Multiplexer)</span>
                    </label>
                    <div class="form-text mt-2">Gunakan ini jika Anda ingin menyalin data webhook ke Localhost / Development server.</div>
                </div>

                @if (($settings['webhook_forward_enabled'] ?? '0') == '1')
                <div class="mb-5 fv-row" id="forwarder_config">
                    <label class="form-label fw-bold">Forward URL</label>
                    <input type="text" name="webhook_forward_url" class="form-control" 
                           placeholder="https://your-localhost.ngrok.io/webhook"
                           value="{{ $settings['webhook_forward_url'] ?? '' }}">
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
