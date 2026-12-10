// Dependency-free payment receipt generator.
// Builds a self-contained, print-optimized HTML document from the order invoice
// payload returned by GET /orders/{id}/invoice and opens it in a new window so the
// customer can print it or "Save as PDF" — no PDF library required.

const BRAND = {
  name: "Adorzotno Limited",
  tagline: "Affection For Child, Care For All",
};

const escapeHtml = (value) =>
  String(value ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");

const toNumber = (value) => {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
};

const money = (value) => `Tk ${toNumber(value).toFixed(2)}`;

const formatDate = (iso) => {
  if (!iso) return "—";
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return "—";
  return date.toLocaleString("en-GB", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
};

const prettyLabel = (value) =>
  String(value ?? "")
    .replace(/[_-]+/g, " ")
    .replace(/\b\w/g, (c) => c.toUpperCase());

const methodLabel = (payment) => {
  if (!payment) return "Online Payment";
  if (payment.card_type) return prettyLabel(payment.card_type);
  if (payment.method) return prettyLabel(payment.method);
  return "Online Payment";
};

/**
 * Build the full HTML string for the receipt.
 * @param {object} data - the invoice payload ({ invoice, payment, order }).
 */
export function buildReceiptHtml(data) {
  const invoice = data?.invoice || {};
  const payment = data?.payment || null;
  const items = Array.isArray(invoice.items) ? invoice.items : [];

  const isPaid =
    invoice.payment_status === "paid" || payment?.status === "paid";
  const statusText = isPaid ? "PAID" : prettyLabel(invoice.payment_status || "Pending");

  const itemsRows = items
    .map(
      (item, index) => `
        <tr>
          <td class="c-idx">${index + 1}</td>
          <td>
            <div class="p-name">${escapeHtml(item.product_name || "Product")}</div>
            <div class="p-sku">SKU: ${escapeHtml(item.sku_code || "N/A")}</div>
          </td>
          <td class="c-num">${toNumber(item.quantity)}</td>
          <td class="c-num">${money(item.unit_price)}</td>
          <td class="c-num">${money(item.line_total)}</td>
        </tr>`
    )
    .join("");

  const discountRow =
    toNumber(invoice.discount_amount) > 0
      ? `<div class="t-row"><span>Discount</span><span>- ${money(invoice.discount_amount)}</span></div>`
      : "";

  const paymentRows = payment
    ? `
      <div class="pay">
        <div class="pay-title">Payment Details</div>
        <div class="pay-grid">
          <div><span>Gateway</span><strong>${escapeHtml(prettyLabel(payment.provider || "SSLCommerz"))}</strong></div>
          <div><span>Method</span><strong>${escapeHtml(methodLabel(payment))}</strong></div>
          <div><span>Transaction ID</span><strong>${escapeHtml(payment.transaction_id || "—")}</strong></div>
          <div><span>Gateway Ref</span><strong>${escapeHtml(payment.gateway_reference || "—")}</strong></div>
          <div><span>Paid At</span><strong>${escapeHtml(formatDate(payment.paid_at))}</strong></div>
          <div><span>Amount Paid</span><strong>${money(payment.amount ?? invoice.paid_total)}</strong></div>
        </div>
      </div>`
    : "";

  return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>Receipt ${escapeHtml(invoice.order_no || "")}</title>
<style>
  * { box-sizing: border-box; }
  body {
    font-family: "Segoe UI", Roboto, Arial, sans-serif;
    color: #1f2937;
    margin: 0;
    background: #f3f4f6;
    padding: 24px;
  }
  .sheet {
    max-width: 640px;
    margin: 0 auto;
    background: #fff;
    border-radius: 14px;
    box-shadow: 0 8px 28px rgba(0,0,0,.08);
    overflow: hidden;
  }
  .head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    padding: 24px 28px;
    border-bottom: 2px solid #eef0f5;
  }
  .brand-name { font-size: 20px; font-weight: 800; color: #1d4ed8; letter-spacing: .3px; }
  .brand-tag { font-size: 12px; color: #6b7280; margin-top: 2px; }
  .doc-title { text-align: right; }
  .doc-title h1 { font-size: 16px; margin: 0; letter-spacing: 2px; color: #111827; }
  .badge {
    display: inline-block; margin-top: 8px; padding: 4px 12px; border-radius: 999px;
    font-size: 12px; font-weight: 700; letter-spacing: .5px;
    background: ${isPaid ? "#dcfce7" : "#fef3c7"};
    color: ${isPaid ? "#15803d" : "#b45309"};
  }
  .meta {
    display: grid; grid-template-columns: 1fr 1fr; gap: 6px 24px;
    padding: 18px 28px; font-size: 13px; border-bottom: 1px solid #eef0f5;
  }
  .meta span { color: #6b7280; }
  .meta strong { color: #111827; font-weight: 600; }
  table { width: 100%; border-collapse: collapse; }
  thead th {
    text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .4px;
    color: #6b7280; padding: 12px 28px; background: #f9fafb; border-bottom: 1px solid #eef0f5;
  }
  tbody td { padding: 12px 28px; border-bottom: 1px solid #f1f3f7; font-size: 13px; vertical-align: top; }
  .c-idx { color: #9ca3af; width: 28px; }
  .c-num { text-align: right; white-space: nowrap; }
  thead th.c-num { text-align: right; }
  .p-name { font-weight: 600; color: #111827; }
  .p-sku { font-size: 11px; color: #9ca3af; margin-top: 2px; }
  .totals { padding: 16px 28px; display: flex; flex-direction: column; gap: 8px; }
  .t-row { display: flex; justify-content: space-between; font-size: 13px; color: #4b5563; }
  .t-grand {
    display: flex; justify-content: space-between; align-items: center;
    margin-top: 6px; padding: 12px 16px; border-radius: 10px; background: #f3f6ff;
  }
  .t-grand span { font-weight: 700; color: #111827; }
  .t-grand strong { font-size: 20px; color: #1d4ed8; }
  .pay { margin: 4px 28px 8px; padding: 16px; border: 1px dashed #d1d5db; border-radius: 10px; background: #fafbff; }
  .pay-title { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; color: #374151; margin-bottom: 10px; }
  .pay-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 20px; font-size: 12.5px; }
  .pay-grid span { display: block; color: #6b7280; }
  .pay-grid strong { color: #111827; word-break: break-all; }
  .foot { text-align: center; padding: 18px 28px 26px; color: #6b7280; font-size: 12px; }
  .actions { max-width: 640px; margin: 16px auto 0; text-align: center; }
  .actions button {
    font: inherit; cursor: pointer; border: none; border-radius: 10px;
    padding: 10px 22px; margin: 0 6px; font-weight: 600;
    background: #1d4ed8; color: #fff;
  }
  .actions .ghost { background: #e5e7eb; color: #374151; }
  @media print {
    body { background: #fff; padding: 0; }
    .sheet { box-shadow: none; border-radius: 0; max-width: 100%; }
    .actions { display: none; }
    @page { margin: 14mm; }
  }
</style>
</head>
<body>
  <div class="sheet">
    <div class="head">
      <div>
        <div class="brand-name">${escapeHtml(BRAND.name)}</div>
        <div class="brand-tag">${escapeHtml(BRAND.tagline)}</div>
      </div>
      <div class="doc-title">
        <h1>PAYMENT RECEIPT</h1>
        <span class="badge">${escapeHtml(statusText)}</span>
      </div>
    </div>

    <div class="meta">
      <div><span>Order No</span><br/><strong>${escapeHtml(invoice.order_no || "—")}</strong></div>
      <div><span>Invoice No</span><br/><strong>${escapeHtml(invoice.invoice_no || "—")}</strong></div>
      <div><span>Issued</span><br/><strong>${escapeHtml(formatDate(invoice.issued_at))}</strong></div>
      <div><span>Customer</span><br/><strong>${escapeHtml(invoice.customer_name || "—")}</strong></div>
      <div><span>Phone</span><br/><strong>${escapeHtml(invoice.customer_phone || "—")}</strong></div>
      <div><span>Ship To</span><br/><strong>${escapeHtml(invoice.shipping_address || "—")}</strong></div>
    </div>

    <table>
      <thead>
        <tr>
          <th class="c-idx">#</th>
          <th>Item</th>
          <th class="c-num">Qty</th>
          <th class="c-num">Unit</th>
          <th class="c-num">Total</th>
        </tr>
      </thead>
      <tbody>
        ${itemsRows || `<tr><td colspan="5" style="text-align:center;color:#9ca3af;">No items</td></tr>`}
      </tbody>
    </table>

    <div class="totals">
      <div class="t-row"><span>Subtotal</span><span>${money(invoice.sub_total)}</span></div>
      ${discountRow}
      <div class="t-row"><span>Delivery Charge</span><span>${money(invoice.shipping_fee)}</span></div>
      <div class="t-grand"><span>Total Paid</span><strong>${money(invoice.grand_total)}</strong></div>
    </div>

    ${paymentRows}

    <div class="foot">
      Thank you for shopping with ${escapeHtml(BRAND.name)}.<br/>
      This is a computer-generated receipt and does not require a signature.
    </div>
  </div>

  <div class="actions">
    <button onclick="window.print()">Print / Save as PDF</button>
    <button class="ghost" onclick="window.close()">Close</button>
  </div>
</body>
</html>`;
}

/**
 * Open the receipt in a new window and trigger the print dialog.
 * Falls back to downloading an .html file if a popup is blocked.
 * @param {object} data - invoice payload from the API.
 * @returns {boolean} whether a print window was opened.
 */
export function openReceipt(data) {
  const html = buildReceiptHtml(data);
  const win = typeof window !== "undefined" ? window.open("", "_blank", "width=720,height=900") : null;

  if (win && win.document) {
    win.document.open();
    win.document.write(html);
    win.document.close();
    win.focus();
    // Give the new document a tick to lay out before invoking print.
    setTimeout(() => {
      try {
        win.print();
      } catch {
        /* user can still print from the button in the window */
      }
    }, 400);
    return true;
  }

  // Popup blocked — download as a standalone HTML file instead.
  const blob = new Blob([html], { type: "text/html" });
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `receipt-${data?.invoice?.order_no || "order"}.html`;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  setTimeout(() => URL.revokeObjectURL(url), 2000);
  return false;
}
