import React, { useState } from 'react';
import { ChevronLeft, ChevronRight, Package, RefreshCw, Search, ShoppingBag } from 'lucide-react';
import { useApiData } from '../hooks/useApiData';

interface OrderRow {
  id: string;
  order_number: string;
  customer_id: string;
  customer_number: string | null;
  customer_name: string | null;
  customer_phone: string | null;
  product_id: string | null;
  product_name: string | null;
  items: string;
  quantity: number | null;
  subtotal: number | null;
  shipping_cost: number | null;
  total_amount: number;
  currency_code: string | null;
  delivery_address: string | null;
  timezone: string | null;
  status: string;
  ordered_at: string;
  line_items?: Array<{ product_id: string; product_name: string; quantity: number; unit_price: number; line_total: number; currency_code: string | null }>;
}

interface OrdersResponse {
  orders: OrderRow[];
  pagination: { total: number; limit: number; offset: number };
}

const PAGE_SIZE = 50;

export const OrdersPage: React.FC = () => {
  const [query, setQuery] = useState('');
  const [status, setStatus] = useState('');
  const [offset, setOffset] = useState(0);
  const path = `/orders?limit=${PAGE_SIZE}&offset=${offset}&q=${encodeURIComponent(query.trim())}&status=${encodeURIComponent(status)}`;
  const ordersQ = useApiData<OrdersResponse>(path, [query, status, offset]);
  const orders = ordersQ.data?.orders ?? [];
  const total = ordersQ.data?.pagination.total ?? 0;
  const end = Math.min(offset + PAGE_SIZE, total);

  const formatAmount = (amount: number, currency: string | null) => {
    const code = currency || 'BDT';
    try { return new Intl.NumberFormat(undefined, { style: 'currency', currency: code, maximumFractionDigits: 2 }).format(amount); }
    catch { return `${amount.toFixed(2)} ${code}`; }
  };

  return (
    <section className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <div className="flex items-center gap-2 text-sm font-medium text-slate-500"><ShoppingBag className="h-4 w-4" /> Sales</div>
          <h1 className="mt-1 text-2xl font-bold tracking-tight text-slate-900">Orders</h1>
          <p className="mt-1 text-sm text-slate-500">Orders recorded for the selected tenant.</p>
        </div>
        <button type="button" onClick={ordersQ.reload} className="inline-flex items-center justify-center gap-2 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">
          <RefreshCw className={`h-4 w-4 ${ordersQ.loading ? 'animate-spin' : ''}`} /> Refresh
        </button>
      </div>

      <div className="flex flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-3 sm:flex-row">
        <label className="relative flex-1">
          <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
          <input value={query} onChange={(event) => { setQuery(event.target.value); setOffset(0); }} placeholder="Search order, customer, phone, or product" className="w-full rounded-xl border border-slate-200 py-2.5 pl-9 pr-3 text-sm outline-none focus:border-slate-400" />
        </label>
        <select value={status} onChange={(event) => { setStatus(event.target.value); setOffset(0); }} className="rounded-xl border border-slate-200 bg-white px-3 py-2.5 text-sm text-slate-700 outline-none focus:border-slate-400">
          <option value="">All statuses</option>
          <option value="confirmed">Confirmed</option>
          <option value="pending">Pending</option>
          <option value="processing">Processing</option>
          <option value="shipped">Shipped</option>
          <option value="delivered">Delivered</option>
          <option value="cancelled">Cancelled</option>
        </select>
      </div>

      {ordersQ.error && <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{ordersQ.error}</div>}
      <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div className="flex items-center justify-between border-b border-slate-100 px-4 py-3 text-sm text-slate-500">
          <span>{ordersQ.loading ? 'Loading orders…' : `${total.toLocaleString()} orders`}</span>
          {total > 0 && <div className="flex items-center gap-2"><span>{offset + 1}–{end}</span><button disabled={offset === 0 || ordersQ.loading} onClick={() => setOffset(Math.max(0, offset - PAGE_SIZE))} className="rounded-lg p-1.5 hover:bg-slate-100 disabled:opacity-40" aria-label="Previous page"><ChevronLeft className="h-4 w-4" /></button><button disabled={end >= total || ordersQ.loading} onClick={() => setOffset(offset + PAGE_SIZE)} className="rounded-lg p-1.5 hover:bg-slate-100 disabled:opacity-40" aria-label="Next page"><ChevronRight className="h-4 w-4" /></button></div>}
        </div>
        {orders.length === 0 && !ordersQ.loading ? (
          <div className="flex flex-col items-center px-6 py-16 text-center"><Package className="h-9 w-9 text-slate-300" /><h2 className="mt-3 font-semibold text-slate-800">{query || status ? 'No matching orders' : 'No orders yet'}</h2><p className="mt-1 text-sm text-slate-500">New confirmed orders will appear here.</p></div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[900px] text-left text-sm">
              <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-4 py-3 font-semibold">Order</th><th className="px-4 py-3 font-semibold">Customer</th><th className="px-4 py-3 font-semibold">Product</th><th className="px-4 py-3 font-semibold">Qty</th><th className="px-4 py-3 font-semibold">Total</th><th className="px-4 py-3 font-semibold">Status</th><th className="px-4 py-3 font-semibold">Ordered</th></tr></thead>
              <tbody className="divide-y divide-slate-100">
                {orders.map((order) => (
                  <tr key={order.id} className="align-top hover:bg-slate-50/70">
                    <td className="px-4 py-3"><div className="font-semibold text-slate-900">{order.order_number}</div></td>
                    <td className="px-4 py-3"><div className="font-medium text-slate-800">{order.customer_name || 'Customer'}</div>{order.customer_number && <div className="text-xs text-slate-400">{order.customer_number}</div>}<div className="text-xs text-slate-500">{order.customer_phone || 'Phone not recorded'}</div>{order.delivery_address && <div className="mt-1 max-w-56 text-xs text-slate-500">{order.delivery_address}</div>}</td>
                    <td className="px-4 py-3"><div className="font-medium text-slate-800">{order.line_items?.length ? order.line_items.map((line) => <div key={`${line.product_id}-${line.quantity}-${line.line_total}`}>{line.quantity} × {line.product_name}</div>) : (order.product_name || order.items || 'Product')}</div>{order.subtotal !== null && order.shipping_cost !== null && <div className="mt-1 text-xs text-slate-500">Items {formatAmount(order.subtotal, order.currency_code)} · Shipping {formatAmount(order.shipping_cost, order.currency_code)}</div>}</td>
                    <td className="px-4 py-3 text-slate-700">{order.quantity ?? '—'}</td>
                    <td className="px-4 py-3 font-semibold text-slate-900">{formatAmount(order.total_amount, order.currency_code)}</td>
                    <td className="px-4 py-3"><span className="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-xs font-medium capitalize text-slate-700">{order.status.replace(/[_-]/g, ' ')}</span></td>
                    <td className="whitespace-nowrap px-4 py-3 text-slate-600">{order.ordered_at || '—'}{order.timezone && <div className="mt-0.5 text-xs text-slate-400">{order.timezone}</div>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </section>
  );
};
