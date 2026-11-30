<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CheckoutController extends Controller
{
    /**
     * Khởi tạo đơn hàng và chuyển sang trang thanh toán VietQR (SePay)
     * Hỗ trợ quét bằng App MoMo thật & mọi App Ngân hàng
     */
    public function vietqrPayment(Request $request)
    {
        $cart = session()->get('cart', []);
        $total = 0;

        foreach ($cart as $item) {
            $total += (float) ($item['price'] ?? 0) * (int) ($item['quantity'] ?? 0);
        }

        if ($total <= 0) {
            return redirect()->route('cart.index')->with('error', 'Giỏ hàng trống!');
        }

        $bankCode = trim((string) env('SEPAY_BANK_CODE', ''));
        $accountNo = trim((string) env('SEPAY_ACCOUNT_NO', ''));

        if (empty($bankCode) || empty($accountNo)) {
            return redirect()->route('cart.index')->with(
                'error',
                'Chưa cấu hình tài khoản ngân hàng nhận tiền (SEPAY_BANK_CODE, SEPAY_ACCOUNT_NO) trong file .env!'
            );
        }

        $order = DB::transaction(function () use ($cart, $total) {
            $order = Order::create([
                'user_id' => Auth::check() ? Auth::id() : null,
                'total_amount' => $total,
                'payment_method' => 'vietqr',
                'payment_status' => 'pending',
            ]);

            // Mã chuyển khoản ngắn gọn, duy nhất để app ngân hàng không bị cắt nội dung
            $orderCode = 'HONDA' . $order->id;
            $order->update(['momo_order_id' => $orderCode]);

            foreach ($cart as $id => $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => is_numeric($id) ? $id : null,
                    'product_name' => $item['name'] ?? 'Product',
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                ]);
            }

            return $order;
        });

        return redirect()->route('checkout.vietqr.show', ['orderId' => $order->momo_order_id]);
    }

    /**
     * Hiển thị trang quét mã VietQR cho đơn hàng
     */
    public function showVietqrPage(string $orderId)
    {
        $order = Order::with('items')
            ->where('momo_order_id', $orderId)
            ->firstOrFail();

        if ($order->user_id && Auth::check() && $order->user_id !== Auth::id()) {
            abort(403, 'Bạn không có quyền truy cập đơn hàng này.');
        }

        if ($order->payment_status === 'completed') {
            session()->forget('cart');
            return redirect()->route('orders.show', $order->id)
                ->with('success', 'Đơn hàng đã được thanh toán thành công!');
        }

        $bankCode = trim((string) env('SEPAY_BANK_CODE', 'MB'));
        $accountNo = trim((string) env('SEPAY_ACCOUNT_NO', ''));
        $accountName = trim((string) env('SEPAY_ACCOUNT_NAME', ''));
        $amount = (int) round($order->total_amount);
        $orderCode = $order->momo_order_id;
        // VietinBank + SePay bắt buộc nội dung chuyển khoản bắt đầu bằng "SEVQR "
        $transferContent = 'SEVQR ' . $orderCode;

        $qrUrl = sprintf(
            'https://img.vietqr.io/image/%s-%s-compact2.png?amount=%d&addInfo=%s&accountName=%s',
            urlencode($bankCode),
            urlencode($accountNo),
            $amount,
            urlencode($transferContent),
            urlencode($accountName)
        );

        return view('checkout.vietqr', [
            'order' => $order,
            'qrUrl' => $qrUrl,
            'bankCode' => $bankCode,
            'accountNo' => $accountNo,
            'accountName' => $accountName,
            'amount' => $amount,
            'orderCode' => $orderCode,
            'transferContent' => $transferContent,
            'hasSepayToken' => !empty(env('SEPAY_API_TOKEN')),
        ]);
    }

    /**
     * API kiểm tra trạng thái thanh toán (Polling từ frontend mỗi 3 giây)
     * Tự động gọi SePay API để xác nhận ngay cả khi chạy trên localhost
     */
    public function checkVietqrStatus(string $orderId)
    {
        $order = Order::with('items')->where('momo_order_id', $orderId)->first();

        if (!$order) {
            return response()->json(['status' => 'not_found'], 404);
        }

        if ($order->payment_status === 'completed') {
            session()->forget('cart');
            return response()->json([
                'status' => 'completed',
                'redirect_url' => route('orders.show', $order->id),
            ]);
        }

        // Nếu đang pending, chủ động kiểm tra giao dịch mới nhất qua SePay API
        $apiToken = trim((string) env('SEPAY_API_TOKEN', ''));
        if (!empty($apiToken)) {
            $matchedTxId = $this->findMatchingSepayTransaction($order, $apiToken);
            if ($matchedTxId !== null) {
                $this->completeOrder($order, $matchedTxId);
                session()->forget('cart');

                return response()->json([
                    'status' => 'completed',
                    'redirect_url' => route('orders.show', $order->id),
                ]);
            }
        }

        return response()->json(['status' => $order->payment_status]);
    }

    /**
     * Webhook nhận thông báo giao dịch tức thì từ SePay (khi deploy lên domain/ngrok)
     */
    public function sepayWebhook(Request $request)
    {
        $expectedKey = trim((string) env('SEPAY_WEBHOOK_API_KEY', ''));
        if (!empty($expectedKey)) {
            $authHeader = (string) $request->header('Authorization', '');
            if ($authHeader !== 'Apikey ' . $expectedKey) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }
        }

        $data = $request->all();

        // Chỉ xử lý giao dịch tiền vào
        if (($data['transferType'] ?? '') !== 'in') {
            return response()->json(['success' => true, 'message' => 'Ignored outgoing transfer']);
        }

        $content = strtoupper((string) ($data['content'] ?? ''));
        $transferAmount = (float) ($data['transferAmount'] ?? 0);
        $txId = (string) ($data['id'] ?? $data['referenceCode'] ?? '');

        if (preg_match('/HONDA(\d+)/i', $content, $matches)) {
            $orderCode = 'HONDA' . $matches[1];
            $order = Order::with('items')
                ->where('momo_order_id', $orderCode)
                ->where('payment_status', 'pending')
                ->first();

            if ($order && $transferAmount >= (float) $order->total_amount) {
                $this->completeOrder($order, $txId);
                return response()->json(['success' => true, 'message' => 'Order completed']);
            }
        }

        return response()->json(['success' => true, 'message' => 'No matching pending order']);
    }

    /**
     * Truy vấn SePay API để tìm giao dịch khớp với mã đơn hàng và số tiền
     */
    private function findMatchingSepayTransaction(Order $order, string $apiToken): ?string
    {
        try {
            $response = Http::timeout(6)
                ->withToken($apiToken)
                ->get('https://my.sepay.vn/userapi/transactions/list', [
                    'limit' => 20,
                ]);

            if (!$response->successful()) {
                return null;
            }

            $transactions = $response->json('transactions', []);
            $orderCode = strtoupper((string) $order->momo_order_id);
            $expectedAmount = (float) $order->total_amount;

            foreach ($transactions as $tx) {
                $amountIn = (float) ($tx['amount_in'] ?? 0);
                $content = strtoupper((string) ($tx['transaction_content'] ?? ''));

                if ($amountIn >= $expectedAmount && str_contains($content, $orderCode)) {
                    return (string) ($tx['id'] ?? $tx['reference_number'] ?? '');
                }
            }
        } catch (\Throwable $e) {
            Log::warning('SePay API check failed: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Hoàn tất đơn hàng, cập nhật tồn kho và doanh số (an toàn trước gọi trùng lặp)
     */
    private function completeOrder(Order $order, ?string $transactionId = null): void
    {
        DB::transaction(function () use ($order, $transactionId) {
            $lockedOrder = Order::with('items')->lockForUpdate()->find($order->id);
            if (!$lockedOrder || $lockedOrder->payment_status === 'completed') {
                return;
            }

            $lockedOrder->update([
                'payment_status' => 'completed',
                'momo_trans_id' => $transactionId ?: $lockedOrder->momo_trans_id,
            ]);

            foreach ($lockedOrder->items as $item) {
                $product = Product::find($item->product_id);
                if ($product) {
                    $product->stock = max(0, $product->stock - $item->quantity);
                    $product->sold += $item->quantity;
                    $product->save();
                }
            }
        });
    }

    public function momoPayment(Request $request)
    {
        $cart = session()->get('cart', []);
        $total = 0;

        foreach ($cart as $item) {
            $total += (float) ($item['price'] ?? 0) * (int) ($item['quantity'] ?? 0);
        }

        if ($total <= 0) {
            return redirect()->route('cart.index')->with('error', 'Giỏ hàng trống!');
        }

        $endpoint = "https://test-payment.momo.vn/v2/gateway/api/create";

        $partnerCode = env('MOMO_PARTNER_CODE', 'MOMO');
        $accessKey = env('MOMO_ACCESS_KEY', 'F8BBA842ECF85');
        $secretKey = env('MOMO_SECRET_KEY', 'K951B6PE1waDMi640xX08PD3vg6EkVlz');

        $orderInfo = "Thanh toán đơn hàng mua xe qua Momo";
        $amount = (string) (int) round($total);
        $orderId = time() . "";
        $redirectUrl = route('checkout.momo.return');
        $ipnUrl = route('checkout.momo.return');
        $extraData = "";

        $requestId = time() . "";
        $requestType = "captureWallet";

        $order = Order::create([
            'user_id' => Auth::check() ? Auth::id() : null,
            'total_amount' => $total,
            'payment_method' => 'momo',
            'payment_status' => 'pending',
            'momo_order_id' => $orderId
        ]);

        foreach ($cart as $id => $item) {
            OrderItem::create([
                'order_id' => $order->id,
                'product_id' => is_numeric($id) ? $id : null,
                'product_name' => $item['name'] ?? 'Product',
                'quantity' => $item['quantity'],
                'price' => $item['price']
            ]);
        }

        $rawHash = "accessKey=" . $accessKey
            . "&amount=" . $amount
            . "&extraData=" . $extraData
            . "&ipnUrl=" . $ipnUrl
            . "&orderId=" . $orderId
            . "&orderInfo=" . $orderInfo
            . "&partnerCode=" . $partnerCode
            . "&redirectUrl=" . $redirectUrl
            . "&requestId=" . $requestId
            . "&requestType=" . $requestType;

        $signature = hash_hmac("sha256", $rawHash, $secretKey);

        $data = [
            'partnerCode' => $partnerCode,
            'partnerName' => "Honda Motorbike Test",
            'storeId' => "MomoTestStore",
            'requestId' => $requestId,
            'amount' => (int) $amount,
            'orderId' => $orderId,
            'orderInfo' => $orderInfo,
            'redirectUrl' => $redirectUrl,
            'ipnUrl' => $ipnUrl,
            'lang' => 'vi',
            'extraData' => $extraData,
            'requestType' => $requestType,
            'signature' => $signature
        ];

        $result = $this->execPostRequest($endpoint, json_encode($data));
        $jsonResult = json_decode($result, true);

        if (isset($jsonResult['payUrl'])) {
            return redirect($jsonResult['payUrl']);
        }

        return redirect()->route('cart.index')->with('error', 'Lỗi khởi tạo thanh toán Momo: ' . ($jsonResult['message'] ?? ''));
    }

    public function momoReturn(Request $request)
    {
        $order = Order::with('items')->where('momo_order_id', $request->orderId)->first();

        if ($request->resultCode == 0) {
            if ($order) {
                $this->completeOrder($order, $request->transId ?? null);
            }
            session()->forget('cart');
            return redirect()->route('home')->with('success', 'Thanh toán đơn hàng thành công qua Momo!');
        } else {
            if ($order && $order->payment_status != 'completed') {
                $order->update([
                    'payment_status' => 'failed'
                ]);
            }
            return redirect()->route('cart.index')->with('error', 'Thanh toán thất bại hoặc đã bị hủy!');
        }
    }

    private function execPostRequest($url, $data)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt(
            $ch,
            CURLOPT_HTTPHEADER,
            array(
                'Content-Type: application/json',
                'Content-Length: ' . strlen($data)
            )
        );
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        $result = curl_exec($ch);
        curl_close($ch);
        return $result;
    }
}
