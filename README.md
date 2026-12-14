# SHOPAGG PayPal 支付网关（`shopagg-paypal`）v1.0.0

为 `shopagg-commerce`（SHOPAGG 零售电商）提供 PayPal Orders v2 收款、官方 Webhook 加密验签、回跳自动 Capture 对账与后台退款能力。

## 功能特性
- **PayPal Orders v2**：创建 `CAPTURE` 意图订单并跳转 PayPal 官方收银台，支持 Sandbox / Live 一键切换；
- **回跳自动 Capture 与主动对账**：买家授权返回时自动调用 `/v2/checkout/orders/{id}/capture` 完成请款并入账；
- **Webhook 官方验签**：调用 PayPal `/v1/notifications/verify-webhook-signature` 校验回调真实性，防止伪造支付通知；
- **后台退款**：支持通过 `/v2/payments/captures/{capture_id}/refund` 执行退款（自动兼容传入 Order ID 或 Capture ID）。

## 配置步骤
1. 先安装并启用 `shopagg-commerce >= 1.0.0`；
2. 安装并启用 `shopagg-paypal`，在插件设置填入 `Client ID`、`Client Secret`，测试期开启 `Sandbox`；
3. 在 PayPal Developer 后台配置 Webhook URL：`https://你的域名/commerce/payment/webhook/paypal`，勾选 `CHECKOUT.ORDER.APPROVED`、`PAYMENT.CAPTURE.COMPLETED`、`PAYMENT.CAPTURE.REFUNDED`，将生成的 `Webhook ID` 填入插件设置。

## 停用与卸载
停用后结账页自动隐藏 PayPal 选项，不影响已创建的订单与历史交易记录。
