@extends('layouts.app')

@section('content')
<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-lg-9">
            <div class="card border-0 shadow-lg rounded-4 overflow-hidden">
                <div class="card-header text-white p-4 d-flex justify-content-between align-items-center" style="background: linear-gradient(135deg, #cc0000 0%, #990000 100%);">
                    <div>
                        <h4 class="mb-1 fw-bold">
                            <i class="fa-solid fa-qrcode me-2"></i>Thanh toán chuyển khoản QR (VietQR)
                        </h4>
                        <p class="mb-0 opacity-75 small">Quét bằng App MoMo hoặc App Ngân hàng bất kỳ — Tự động xác nhận tức thì</p>
                    </div>
                    <span class="badge bg-light text-danger fs-6 px-3 py-2 rounded-pill">
                        Mã đơn: #{{ $orderCode }}
                    </span>
                </div>

                <div class="card-body p-4 p-md-5">
                    @if(!$hasSepayToken)
                        <div class="alert alert-warning rounded-3 mb-4">
                            <i class="fa-solid fa-triangle-exclamation me-2"></i>
                            <strong>Lưu ý cấu hình:</strong> Bạn chưa điền <code>SEPAY_API_TOKEN</code> trong file <code>.env</code>. Mã QR vẫn quét chuyển tiền bình thường, nhưng để website <strong>tự động báo thành công</strong>, hãy lấy API Token từ SePay.vn và dán vào <code>.env</code>.
                        </div>
                    @endif

                    <!-- Trạng thái chờ / thành công -->
                    <div id="payment-status-box" class="alert alert-info d-flex align-items-center justify-content-between rounded-3 mb-4">
                        <div class="d-flex align-items-center">
                            <div class="spinner-border spinner-border-sm text-primary me-3" role="status" id="status-spinner"></div>
                            <div>
                                <strong id="status-title">Đang chờ thanh toán...</strong>
                                <div class="small text-muted" id="status-subtitle">
                                    Hệ thống đang tự động kiểm tra giao dịch mỗi 3 giây. Vui lòng không đóng trang này.
                                </div>
                            </div>
                        </div>
                        <span class="badge bg-primary rounded-pill px-3 py-2" id="countdown-badge">15:00</span>
                    </div>

                    <div class="row g-4 align-items-center">
                        <!-- Cột trái: Mã QR -->
                        <div class="col-md-6 text-center">
                            <div class="p-3 bg-light rounded-4 border d-inline-block shadow-sm">
                                <img src="{{ $qrUrl }}" alt="Mã thanh toán VietQR" class="img-fluid rounded-3" style="max-width: 310px;">
                            </div>
                            <div class="mt-3 text-muted small">
                                <i class="fa-solid fa-mobile-screen-button me-1 text-danger"></i>
                                Mở <strong>App Ngân hàng</strong> hoặc <strong>MoMo</strong> → Chọn <strong>Quét QR</strong>
                            </div>
                        </div>

                        <!-- Cột phải: Thông tin chuyển khoản thủ công -->
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-3 text-dark">Thông tin chuyển khoản</h5>

                            <div class="list-group list-group-flush rounded-3 border">
                                <div class="list-group-item d-flex justify-content-between align-items-center py-3">
                                    <span class="text-muted">Ngân hàng</span>
                                    <strong class="text-dark">{{ strtoupper($bankCode) }}</strong>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center py-3">
                                    <span class="text-muted">Chủ tài khoản</span>
                                    <strong class="text-dark">{{ $accountName ?: 'Chưa cấu hình' }}</strong>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center py-3">
                                    <span class="text-muted">Số tài khoản</span>
                                    <div>
                                        <strong class="text-dark me-2" id="copy-acc">{{ $accountNo }}</strong>
                                        <button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" onclick="copyText('{{ $accountNo }}', this)">Copy</button>
                                    </div>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center py-3">
                                    <span class="text-muted">Số tiền</span>
                                    <strong class="text-danger fs-5">{{ number_format($amount, 0, ',', '.') }} VNĐ</strong>
                                </div>
                                <div class="list-group-item d-flex justify-content-between align-items-center py-3 bg-light">
                                    <span class="text-muted">Nội dung CK</span>
                                    <div>
                                        <strong class="text-primary fs-6 me-2">{{ $transferContent }}</strong>
                                        <button type="button" class="btn btn-sm btn-outline-primary py-0 px-2" onclick="copyText('{{ $transferContent }}', this)">Copy</button>
                                    </div>
                                </div>
                            </div>

                            <p class="text-muted small mt-3 mb-0">
                                <i class="fa-solid fa-circle-info me-1 text-info"></i>
                                Giữ nguyên <strong>số tiền</strong> và <strong>nội dung chuyển khoản</strong> để hệ thống tự động xác nhận đơn hàng ngay lập tức.
                            </p>
                        </div>
                    </div>

                    <hr class="my-4">

                    <!-- Danh sách sản phẩm trong đơn -->
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <a href="{{ route('cart.index') }}" class="btn btn-outline-secondary rounded-pill px-4">
                            <i class="fa-solid fa-arrow-left me-1"></i> Quay lại giỏ hàng
                        </a>
                        <button type="button" id="btn-manual-check" class="btn btn-danger rounded-pill px-4 fw-bold" style="background-color: #cc0000;">
                            <i class="fa-solid fa-rotate me-1"></i> Tôi đã chuyển khoản, kiểm tra ngay
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function copyText(text, btn) {
    navigator.clipboard.writeText(text).then(() => {
        const oldText = btn.textContent;
        btn.textContent = 'Đã copy!';
        setTimeout(() => btn.textContent = oldText, 1500);
    });
}

document.addEventListener('DOMContentLoaded', function () {
    const statusUrl = "{{ route('checkout.vietqr.status', ['orderId' => $orderCode]) }}";
    const statusBox = document.getElementById('payment-status-box');
    const statusSpinner = document.getElementById('status-spinner');
    const statusTitle = document.getElementById('status-title');
    const statusSubtitle = document.getElementById('status-subtitle');
    const manualBtn = document.getElementById('btn-manual-check');
    const countdownBadge = document.getElementById('countdown-badge');

    let isChecking = false;
    let isCompleted = false;
    let remainingSeconds = 15 * 60;

    // Đếm ngược 15 phút
    const countdownTimer = setInterval(() => {
        if (isCompleted) {
            clearInterval(countdownTimer);
            return;
        }
        remainingSeconds = Math.max(0, remainingSeconds - 1);
        const mins = String(Math.floor(remainingSeconds / 60)).padStart(2, '0');
        const secs = String(remainingSeconds % 60).padStart(2, '0');
        countdownBadge.textContent = `${mins}:${secs}`;
    }, 1000);

    async function checkPaymentStatus() {
        if (isChecking || isCompleted) return;
        isChecking = true;

        try {
            const res = await fetch(statusUrl, {
                headers: { 'Accept': 'application/json' }
            });
            const data = await res.json();

            if (data.status === 'completed') {
                isCompleted = true;
                clearInterval(pollTimer);
                clearInterval(countdownTimer);

                statusBox.className = 'alert alert-success d-flex align-items-center justify-content-between rounded-3 mb-4';
                statusSpinner.className = 'fa-solid fa-circle-check text-success fs-4 me-3';
                statusTitle.textContent = 'Thanh toán thành công!';
                statusSubtitle.textContent = 'Đã nhận được tiền chuyển khoản. Đang chuyển hướng tới chi tiết đơn hàng...';
                countdownBadge.className = 'badge bg-success rounded-pill px-3 py-2';
                countdownBadge.textContent = 'Hoàn tất';

                setTimeout(() => {
                    window.location.href = data.redirect_url || "{{ route('orders.index') }}";
                }, 1500);
            }
        } catch (err) {
            console.error('Lỗi kiểm tra trạng thái thanh toán:', err);
        } finally {
            isChecking = false;
        }
    }

    // Tự động kiểm tra mỗi 3 giây
    const pollTimer = setInterval(checkPaymentStatus, 3000);

    // Nút kiểm tra thủ công ngay lập tức
    manualBtn.addEventListener('click', function () {
        manualBtn.disabled = true;
        manualBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin me-1"></i> Đang kiểm tra...';
        checkPaymentStatus().finally(() => {
            if (!isCompleted) {
                manualBtn.disabled = false;
                manualBtn.innerHTML = '<i class="fa-solid fa-rotate me-1"></i> Tôi đã chuyển khoản, kiểm tra ngay';
            }
        });
    });
});
</script>
@endsection
