import React from 'react';
import { ExternalLink, LoaderCircle, Package, RefreshCw, Search } from 'lucide-react';
import { useUrlQueryState } from '../../hooks/useUrlQueryState';
import { ProductRecord } from '../../types/knowledge';
import { useCurrency } from '../../context/CurrencyContext';

interface ProductCatalogueViewProps {
  products: ProductRecord[];
  loading: boolean;
  error: string | null;
  onRefreshProducts: () => void;
}

export const ProductCatalogueView: React.FC<ProductCatalogueViewProps> = ({
  products,
  loading,
  error,
  onRefreshProducts,
}) => {
  const { formatRawAmount } = useCurrency();
  const [searchQuery, setSearchQuery] = useUrlQueryState<string>('q', '', undefined, true);
  const normalizedQuery = searchQuery.trim().toLocaleLowerCase();
  const filteredProducts = normalizedQuery
    ? products.filter((product) =>
        [product.name, product.sku, product.category, product.description]
          .filter(Boolean)
          .some((value) => value.toLocaleLowerCase().includes(normalizedQuery))
      )
    : products;

  const formatPrice = (product: ProductRecord) => {
    const amount = Number(product.price);
    return Number.isFinite(amount)
      ? formatRawAmount(amount, product.currency)
      : product.price;
  };

  const getStockLabel = (product: ProductRecord) => {
    const stockCount = Number.isFinite(product.stockCount) ? product.stockCount : 0;
    if (product.inventoryStatus === 'Out of Stock' || stockCount <= 0) {
      return 'Out of stock';
    }

    return product.inventoryStatus === 'Low Stock' ? 'Low stock' : 'In stock';
  };

  return (
    <section aria-labelledby="product-catalogue-title" aria-busy={loading} className="space-y-5">
      <header className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <h2 id="product-catalogue-title" className="text-xl font-semibold tracking-tight text-ui-primary">
            Product catalogue
          </h2>
          <p className="mt-1 max-w-prose text-sm leading-6 text-ui-secondary">
            AI product answers use the catalogue managed in your MamePilot inventory.
          </p>
        </div>
        <a
          href="/#/products"
          className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-ui-action px-4 text-sm font-semibold text-ui-on-action hover:bg-ui-action-hover active:bg-ui-action-active focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-border-focus"
        >
          Manage products in MamePilot
          <ExternalLink aria-hidden="true" className="h-4 w-4" />
        </a>
      </header>

      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <label className="relative block w-full sm:max-w-sm">
          <span className="sr-only">Search the MamePilot catalogue</span>
          <Search
            aria-hidden="true"
            className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-ui-secondary"
          />
          <input
            type="search"
            value={searchQuery}
            onChange={(event) => setSearchQuery(event.target.value)}
            placeholder="Search products"
            className="min-h-11 w-full rounded-xl border border-ui-border-strong bg-ui-card pl-10 pr-3 text-sm text-ui-primary placeholder:text-ui-secondary focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-border-focus"
          />
        </label>
        <div className="flex items-center justify-between gap-3 sm:justify-end">
          <p className="text-sm text-ui-secondary" aria-live="polite">
            {filteredProducts.length} {filteredProducts.length === 1 ? 'product' : 'products'}
          </p>
          <button
            type="button"
            onClick={onRefreshProducts}
            aria-busy={loading}
            className="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-ui-border-strong bg-ui-card px-3 text-sm font-medium text-ui-primary hover:bg-ui-sunken active:bg-ui-sunken focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-border-focus"
          >
            {loading ? (
              <LoaderCircle aria-hidden="true" className="h-4 w-4 animate-spin motion-reduce:animate-none" />
            ) : (
              <RefreshCw aria-hidden="true" className="h-4 w-4" />
            )}
            {loading ? 'Refreshing' : 'Refresh'}
          </button>
        </div>
      </div>

      {error && (
        <div
          className="rounded-xl border border-ui-error-border bg-ui-error-bg px-4 py-3 text-sm text-ui-error-text"
          role="alert"
        >
          <p>{error}</p>
          <button
            type="button"
            onClick={onRefreshProducts}
            className="mt-2 min-h-11 rounded-lg font-semibold underline underline-offset-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-border-focus"
          >
            Try again
          </button>
        </div>
      )}

      {!error && loading && products.length === 0 && (
        <div className="flex min-h-40 items-center justify-center gap-3 rounded-2xl border border-ui-border-default bg-ui-card text-sm text-ui-secondary" role="status">
          <LoaderCircle aria-hidden="true" className="h-5 w-5 animate-spin motion-reduce:animate-none" />
          Loading products from MamePilot
        </div>
      )}

      {!error && !loading && products.length === 0 && (
        <div className="rounded-2xl border border-ui-border-default bg-ui-card px-6 py-10 text-center">
          <Package aria-hidden="true" className="mx-auto h-8 w-8 text-ui-secondary" />
          <h3 className="mt-3 text-base font-semibold text-ui-primary">Your catalogue is empty</h3>
          <p className="mx-auto mt-2 max-w-prose text-sm leading-6 text-ui-secondary">
            Add products in MamePilot inventory to give the AI accurate product details.
          </p>
          <a
            href="/#/products"
            className="mt-5 inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-ui-border-strong bg-ui-card px-4 text-sm font-semibold text-ui-primary hover:bg-ui-sunken active:bg-ui-sunken focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ui-border-focus"
          >
            Open MamePilot inventory
            <ExternalLink aria-hidden="true" className="h-4 w-4" />
          </a>
        </div>
      )}

      {!error && products.length > 0 && filteredProducts.length === 0 && (
        <div className="rounded-2xl border border-ui-border-default bg-ui-card px-6 py-10 text-center">
          <Search aria-hidden="true" className="mx-auto h-7 w-7 text-ui-secondary" />
          <h3 className="mt-3 text-base font-semibold text-ui-primary">No matching products</h3>
          <p className="mt-2 text-sm leading-6 text-ui-secondary">
            Try a different name, SKU, category, or description.
          </p>
        </div>
      )}

      {filteredProducts.length > 0 && (
        <ul className="divide-y divide-ui-border-default overflow-hidden rounded-2xl border border-ui-border-default bg-ui-card">
          {filteredProducts.map((product) => {
            const stockCount = Number.isFinite(product.stockCount) ? product.stockCount : 0;
            return (
              <li key={product.id} className="grid gap-3 px-4 py-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center sm:px-5">
                <div className="min-w-0">
                  <h3 className="break-words text-sm font-semibold text-ui-primary">{product.name}</h3>
                  <p className="mt-1 break-words text-xs text-ui-secondary">
                    SKU: {product.sku || 'Not set'}
                    <span aria-hidden="true"> · </span>
                    {product.category || 'Uncategorized'}
                  </p>
                  {product.description && (
                    <p className="mt-2 break-words text-sm leading-6 text-ui-secondary">
                      {product.description}
                    </p>
                  )}
                </div>
                <div className="flex flex-wrap items-center justify-between gap-x-5 gap-y-2 sm:justify-end">
                  <p className="text-sm font-semibold text-ui-primary">{formatPrice(product)}</p>
                  <p className="text-sm text-ui-secondary">
                    {getStockLabel(product)} <span className="text-ui-secondary">({stockCount})</span>
                  </p>
                </div>
              </li>
            );
          })}
        </ul>
      )}
    </section>
  );
};
