
import React, { useState, useMemo, useEffect, useCallback } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { useQueryClient } from '@tanstack/react-query';
import { Product, hasAdminAccess, isEmployeeRole } from '../types';
import { formatCurrency, ICONS } from '../constants';
import { Button, Table, TableCell, IconButton } from '../components';
import DynamicFilterBar from '../components/DynamicFilterBar';
import Pagination from '../src/components/Pagination';
import { theme } from '../theme';
import { useProductImagesByIds, useProductsPage, useSystemDefaults, useUsersMini, useProductFilterOptions, useUnits } from '../src/hooks/useQueries';
import { useAuth } from '../src/contexts/AuthProvider';
import { DEFAULT_PAGE_SIZE } from '../src/services/supabaseQueries';
import { useDeleteProduct, useDuplicateProduct } from '../src/hooks/useMutations';
import { useToastNotifications } from '../src/contexts/ToastContext';
import FilterBar, { FilterRange } from '../components/FilterBar';
import { useSearch } from '../src/contexts/SearchContext';
import { useResettablePage } from '../src/hooks/useResettablePage';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { buildHistoryBackState, getPositivePageParam } from '../src/utils/navigation';
import { decodeDynamicTextFilterValue, encodeDynamicTextFilterValue, safeDecodeURIComponent } from '../utils';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { getBusinessTerminology } from '../src/utils/businessMode';

const withImageCacheVersion = (imageUrl: string, version: number): string => {
  if (!imageUrl || version <= 0 || imageUrl.startsWith('data:')) return imageUrl;

  const [urlWithoutHash, hash = ''] = imageUrl.split('#', 2);
  const separator = urlWithoutHash.includes('?') ? '&' : '?';
  return `${urlWithoutHash}${separator}v=${version}${hash ? `#${hash}` : ''}`;
};

const Products: React.FC = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const queryClient = useQueryClient();
  const toast = useToastNotifications();
  const { searchQuery, setSearchQuery } = useSearch();
  const { user } = useAuth();
  const { settings: capabilitySettings } = useCapabilities(Boolean(user));
  const terminology = getBusinessTerminology(capabilitySettings?.businessMode);
  const isSofaCover = capabilitySettings?.businessMode === 'sofa_cover';
  const productLabel = terminology.item;
  const productPlural = terminology.items;
  const {
    data: systemDefaults,
    isPending: systemDefaultsLoading,
    isError: systemDefaultsError,
  } = useSystemDefaults();
  const pageSize = systemDefaults?.recordsPerPage || DEFAULT_PAGE_SIZE;
  const canLoadProducts = !systemDefaultsLoading || !!systemDefaults || systemDefaultsError;
  const [searchParams, setSearchParams] = useSearchParams();
  const currentSearchParams = searchParams.toString();
  const urlPage = getPositivePageParam(searchParams.get('page'));
  const [syncedSearchParams, setSyncedSearchParams] = useState<string | null>(null);
  const shouldHydrateFromUrl = syncedSearchParams !== currentSearchParams;
  const [page, setPage] = useState<number>(urlPage);
  const [previewImage, setPreviewImage] = useState<{ src: string; alt: string } | null>(null);
  const [viewProduct, setViewProduct] = useState<Product | null>(null);
  const { data: users = [] } = useUsersMini();
  const { data: units = [] } = useUnits();

  const [createdByFilter, setCreatedByFilter] = useState<string>('all');
  const [createdByNotFilter, setCreatedByNotFilter] = useState<string>('');

  const createdByIds = useMemo(() => {
    const requireMatch = (ids: string[]) => ids.length > 0 ? ids : ['__no_matching_creator__'];
    if (createdByFilter === 'all') return undefined;
    if (createdByFilter === 'admins') return requireMatch(users.filter((u) => u.role === 'Admin').map((u) => u.id));
    if (createdByFilter === 'employees') return requireMatch(users.filter((u) => isEmployeeRole(u.role)).map((u) => u.id));
    if (createdByFilter === 'developers') return requireMatch(users.filter((u) => u.role === 'Developer').map((u) => u.id));
    return [createdByFilter];
  }, [createdByFilter, users]);
  const createdByNotIds = useMemo(() => {
    if (!createdByNotFilter) return undefined;
    if (createdByNotFilter === 'admins') return users.filter((u) => u.role === 'Admin').map((u) => u.id);
    if (createdByNotFilter === 'employees') return users.filter((u) => isEmployeeRole(u.role)).map((u) => u.id);
    if (createdByNotFilter === 'developers') return users.filter((u) => u.role === 'Developer').map((u) => u.id);
    return [createdByNotFilter];
  }, [createdByNotFilter, users]);

  const handleRefreshProducts = useCallback(async () => {
    await Promise.all([
      queryClient.refetchQueries({ queryKey: ['products'], exact: false, type: 'active' }),
      queryClient.refetchQueries({ queryKey: ['product-images'], exact: false, type: 'active' }),
    ]);
  }, [queryClient]);
  const { data: productFilterOpts } = useProductFilterOptions();
  const deleteProductMutation = useDeleteProduct();
  const duplicateProductMutation = useDuplicateProduct();
  const isAdmin = hasAdminAccess(user?.role);
  const { can } = useRolePermissions();
  const canCreateProducts = can('products.create');
  const canEditProducts = can('products.edit');
  const canDeleteProducts = can('products.delete');
  
  const [filterRange, setFilterRange] = useState<FilterRange>('All Time');
  const [nameFilter, setNameFilter] = useState<string>('');
  const [nameNotFilter, setNameNotFilter] = useState<string>('');
  const [categoryFilter, setCategoryFilter] = useState<string>('');
  const [categoryNotFilter, setCategoryNotFilter] = useState<string>('');
  const [stockFilter, setStockFilter] = useState<{ operator: string; value: string } | null>(null);
  const [salePriceFilter, setSalePriceFilter] = useState<{ operator: string; value: string } | null>(null);
  const [purchasePriceFilter, setPurchasePriceFilter] = useState<{ operator: string; value: string } | null>(null);
  const [customDates, setCustomDates] = useState({ from: '', to: '' });
  const pageResetKey = useMemo(
    () => JSON.stringify({
      searchQuery,
      createdByFilter,
      createdByNotFilter,
      categoryFilter,
      categoryNotFilter,
      nameFilter,
      nameNotFilter,
      stockFilter,
      salePriceFilter,
      purchasePriceFilter,
    }),
    [
      searchQuery,
      createdByFilter,
      createdByNotFilter,
      categoryFilter,
      categoryNotFilter,
      nameFilter,
      nameNotFilter,
      stockFilter,
      salePriceFilter,
      purchasePriceFilter,
    ]
  );
  const pageFromStateOrUrl = shouldHydrateFromUrl ? urlPage : page;
  const effectivePage = useResettablePage(pageFromStateOrUrl, setPage, pageResetKey);
  const { data: productsPage, isFetching } = useProductsPage(effectivePage, pageSize, searchQuery, undefined, createdByIds, {
    createdByNotIds,
    category: categoryFilter || undefined,
    categoryNot: categoryNotFilter || undefined,
    name: nameFilter || undefined,
    nameNot: nameNotFilter || undefined,
    stock: stockFilter || undefined,
    salePrice: salePriceFilter || undefined,
    purchasePrice: purchasePriceFilter || undefined,
  }, { enabled: canLoadProducts });
  const products = productsPage?.data ?? [];
  const productIds = useMemo(() => products.map((product) => product.id), [products]);
  const {
    data: productImages = {},
    dataUpdatedAt: productImagesUpdatedAt,
    isFetching: productImagesFetching,
  } = useProductImagesByIds(productIds);
  const total = productsPage?.count ?? 0;
  const totalPages = Math.max(1, Math.ceil(total / pageSize));
  const isRefreshing = isFetching || productImagesFetching;

  const categoryOptions = useMemo(() => {
    return productFilterOpts?.categories || [];
  }, [productFilterOpts]);

  const nameOptions = useMemo(() => {
    return productFilterOpts?.names || [];
  }, [productFilterOpts]);

  const productFilterDefinitions = useMemo(() => {
    const userOptions = [
      { value: 'admins', label: 'Admins' },
      { value: 'employees', label: 'Employees' },
      { value: 'developers', label: 'Developers' },
      ...users
        .slice()
        .sort((a, b) => a.role.localeCompare(b.role))
        .map((u) => ({ value: u.id, label: `${u.role}: ${u.name}` })),
    ];

    return [
      {
        type: 'Created by',
        operators: ['=', '≠'] as const,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return normalized
            ? userOptions.filter((option) => option.label.toLowerCase().includes(normalized))
            : userOptions;
        },
      },
      {
        type: 'Category',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return categoryOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Name',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
        renderOptions: (query: string) => {
          const normalized = query.trim().toLowerCase();
          return nameOptions
            .filter((value) => value.toLowerCase().includes(normalized))
            .map((value) => ({ value, label: value }));
        },
      },
      {
        type: 'Stock',
        operators: ['=', '≠', '<', '>'] as const,
        valueType: 'number' as const,
        allowCustomValue: true,
      },
      {
        type: 'Sale Price',
        operators: ['=', '≠', '<', '>'] as const,
        valueType: 'number' as const,
        allowCustomValue: true,
      },
      {
        type: 'Purchase Price',
        operators: ['=', '≠', '<', '>'] as const,
        valueType: 'number' as const,
        allowCustomValue: true,
      },
    ];
  }, [users, categoryOptions, nameOptions]);

  const initialFilters = useMemo(() => {
    const filters = [];
    const decodeText = (encoded: string, negative = false) => {
      const { contains, value } = decodeDynamicTextFilterValue(encoded);
      return { operator: contains ? (negative ? 'does not contain' : 'contains') : (negative ? '≠' : '='), value };
    };
    if (createdByFilter !== 'all') {
      const user = users.find((u) => u.id === createdByFilter);
      const display = createdByFilter === 'admins' ? 'Admins'
        : createdByFilter === 'employees' ? 'Employees'
        : user ? `${user.role}: ${user.name}` : createdByFilter;
      filters.push({ id: 'created-by', type: 'Created by', operator: '=' as const, value: createdByFilter, display });
    }
    if (createdByNotFilter) {
      const user = users.find((u) => u.id === createdByNotFilter);
      const display = createdByNotFilter === 'admins' ? 'Admins'
        : createdByNotFilter === 'employees' ? 'Employees'
          : createdByNotFilter === 'developers' ? 'Developers'
            : user ? `${user.role}: ${user.name}` : createdByNotFilter;
      filters.push({ id: 'created-by-not', type: 'Created by', operator: '≠' as const, value: createdByNotFilter, display });
    }
    if (categoryFilter) {
      filters.push({ id: 'category', type: 'Category', ...decodeText(categoryFilter) });
    }
    if (categoryNotFilter) {
      filters.push({ id: 'category-not', type: 'Category', ...decodeText(categoryNotFilter, true) });
    }
    if (nameFilter) {
      filters.push({ id: 'name', type: 'Name', ...decodeText(nameFilter) });
    }
    if (nameNotFilter) {
      filters.push({ id: 'name-not', type: 'Name', ...decodeText(nameNotFilter, true) });
    }
    if (stockFilter) {
      filters.push({ id: 'stock', type: 'Stock', operator: stockFilter.operator as any, value: stockFilter.value });
    }
    if (salePriceFilter) {
      filters.push({ id: 'sale-price', type: 'Sale Price', operator: salePriceFilter.operator as any, value: salePriceFilter.value });
    }
    if (purchasePriceFilter) {
      filters.push({ id: 'purchase-price', type: 'Purchase Price', operator: purchasePriceFilter.operator as any, value: purchasePriceFilter.value });
    }
    return filters;
  }, [createdByFilter, createdByNotFilter, categoryFilter, categoryNotFilter, nameFilter, nameNotFilter, stockFilter, salePriceFilter, purchasePriceFilter, users]);

  // Hydrate pagination when the route is loaded directly or its query string changes.
  useEffect(() => {
    if (!shouldHydrateFromUrl) return;

    setPage(urlPage);
    setSyncedSearchParams(currentSearchParams);
  }, [shouldHydrateFromUrl, urlPage, currentSearchParams]);

  // Keep the current page reload-safe without discarding unrelated URL parameters.
  useEffect(() => {
    if (shouldHydrateFromUrl) return;

    const nextSearchParams = new URLSearchParams(currentSearchParams);
    if (effectivePage > 1) {
      nextSearchParams.set('page', String(effectivePage));
    } else {
      nextSearchParams.delete('page');
    }

    if (nextSearchParams.toString() !== currentSearchParams) {
      setSearchParams(nextSearchParams, { replace: true });
    }
  }, [shouldHydrateFromUrl, effectivePage, currentSearchParams, setSearchParams]);

  const filteredProducts = products;

  const handleDelete = async (productId: string) => {
    if (!confirm(`Move this ${productLabel.toLowerCase()} to the recycle bin? You can restore it later.`)) return;
    try {
      await deleteProductMutation.mutateAsync(productId);
      // Cache updated deterministically by mutation hook
      toast.success(`${productLabel} moved to the recycle bin`);
    } catch (err) {
      console.error(`Failed to delete ${productLabel.toLowerCase()}:`, err);
      toast.error(`Failed to delete ${productLabel.toLowerCase()}`);
    }
  };

  const handleDuplicate = async (productId: string) => {
    try {
      const duplicate = await duplicateProductMutation.mutateAsync(productId);
      toast.success(`${productLabel} duplicated as ${duplicate.name}`);
    } catch (err) {
      console.error(`Failed to duplicate ${productLabel.toLowerCase()}:`, err);
      toast.error(`Failed to duplicate ${productLabel.toLowerCase()}`);
    }
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col-reverse sm:flex-row sm:items-center justify-between gap-3 sm:gap-4">
        <div className="flex-1 min-w-0">
          <DynamicFilterBar
            filterDefinitions={productFilterDefinitions}
            initialFilters={initialFilters}
            users={users}
            freeTextLabel={productPlural}
            rawSearchValue={searchQuery}
            onRawSearchChange={setSearchQuery}
            onApply={(appliedFilters) => {
              setPage(1);
              const encodeTextValue = (filter: { operator: string; value: string }) =>
                encodeDynamicTextFilterValue(filter.value, filter.operator.includes('contain'));

              const createdByFilter = appliedFilters.find((f) => f.type === 'Created by' && f.operator === '=');
              const createdByNotFilter = appliedFilters.find((f) => f.type === 'Created by' && f.operator === '≠');
              setCreatedByFilter(createdByFilter?.value ?? 'all');
              setCreatedByNotFilter(createdByNotFilter?.value ?? '');

              const categoryFilter = appliedFilters.find((f) => f.type === 'Category' && (f.operator === '=' || f.operator === 'contains'));
              const categoryNotFilter = appliedFilters.find((f) => f.type === 'Category' && (f.operator === '≠' || f.operator === 'does not contain'));
              setCategoryFilter(categoryFilter ? encodeTextValue(categoryFilter) : '');
              setCategoryNotFilter(categoryNotFilter ? encodeTextValue(categoryNotFilter) : '');

              const nameFilter = appliedFilters.find((f) => f.type === 'Name' && (f.operator === '=' || f.operator === 'contains'));
              const nameNotFilter = appliedFilters.find((f) => f.type === 'Name' && (f.operator === '≠' || f.operator === 'does not contain'));
              setNameFilter(nameFilter ? encodeTextValue(nameFilter) : '');
              setNameNotFilter(nameNotFilter ? encodeTextValue(nameNotFilter) : '');

              const stockFilter = appliedFilters.find((f) => f.type === 'Stock');
              setStockFilter(stockFilter ? { operator: stockFilter.operator, value: stockFilter.value } : null);

              const salePriceFilter = appliedFilters.find((f) => f.type === 'Sale Price');
              setSalePriceFilter(salePriceFilter ? { operator: salePriceFilter.operator, value: salePriceFilter.value } : null);

              const purchasePriceFilter = appliedFilters.find((f) => f.type === 'Purchase Price');
              setPurchasePriceFilter(purchasePriceFilter ? { operator: purchasePriceFilter.operator, value: purchasePriceFilter.value } : null);
            }}
          />
        </div>
        <button
          onClick={handleRefreshProducts}
          disabled={isRefreshing}
          className="hidden items-center gap-1.5 rounded-xl border border-gray-100 bg-white px-3 py-2.5 text-sm font-bold text-gray-500 shadow-sm transition-all hover:bg-gray-50 disabled:opacity-50 sm:flex"
          title="Refresh"
        >
          <svg className={`w-4 h-4 ${isRefreshing ? 'animate-spin' : ''}`} fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>
          Refresh
        </button>
        {canCreateProducts && (
          <Button
            onClick={() => navigate('/products/new', { state: buildHistoryBackState(location) })}
            variant="primary"
            size="md"
            icon={ICONS.Plus}
            mobileFabLabel={`Add ${productLabel.toLowerCase()}`}
          >
            Add {productLabel}
          </Button>
        )}
      </div>
      <Table
        columns={[
          {
            key: 'name',
            label: 'Name',
            render: (_, product) => (
              <div className="flex items-center gap-4 pr-4 sm:pr-0">
                <button
                  type="button"
                  onClick={(event) => {
                    event.stopPropagation();
                    setPreviewImage({
                      src: withImageCacheVersion(productImages[product.id] || '/uploads/Empty_product.png', productImagesUpdatedAt),
                      alt: product.name,
                    });
                  }}
                  className="shrink-0 rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500"
                  aria-label={`View image of ${product.name}`}
                >
                  <img
                    src={withImageCacheVersion(productImages[product.id] || '/uploads/Empty_product.png', productImagesUpdatedAt)}
                    alt=""
                    className="w-12 h-12 rounded-full object-cover border border-gray-100 shadow-sm"
                  />
                </button>
                <div>
                  <p className="font-bold text-gray-900">{product.name}</p>
                  {product.sku && <p className="mt-0.5 text-xs font-semibold text-gray-400" title={safeDecodeURIComponent(product.sku)}>SKU: {safeDecodeURIComponent(product.sku).length > 20 ? safeDecodeURIComponent(product.sku).slice(0, 20) + '...' : safeDecodeURIComponent(product.sku)}</p>}
                </div>
              </div>
            ),
          },
          {
            key: 'category',
            label: 'Category',
            render: (category) => (
              <span className={`px-2.5 py-1 bg-[#ebf4ff] rounded-lg text-[10px] font-black uppercase tracking-widest`}>
                {category}
              </span>
            ),
          },
          {
            key: 'unitId',
            label: 'Unit',
            render: (unitId) => {
              const unit = units.find(u => u.id === unitId);
              return unit ? (
                <span className="text-sm font-medium text-gray-700">{unit.name}</span>
              ) : (
                <span className="text-gray-300">—</span>
              );
            },
          },
          {
            key: isSofaCover ? 'purchasePrice' : 'salePrice',
            label: isSofaCover ? 'Purchase Price' : isAdmin ? 'Sale Price / Purchase Price' : 'Sale Price',
            render: (_price, product) => isSofaCover ? (
              <span className="text-sm font-bold">{formatCurrency(product.purchasePrice)}</span>
            ) : (
              <div className="flex flex-col gap-0.5">
                <div className="flex items-center gap-2">
                  <span className="text-sm font-bold">{formatCurrency(product.salePrice)}</span>
                </div>
                {isAdmin && (
                  <div className="flex items-center gap-2">
                    <span className="text-[11px] font-bold text-gray-600">{formatCurrency(product.purchasePrice)}</span>
                  </div>
                )}
              </div>
            ),
          },
          {
            key: 'stock',
            label: 'Stock',
            align: 'right' as const,
            render: (_stock, product) => (
              <span className={`font-black ${product.stock <= 0 ? 'text-red-600' : product.stock <= 5 ? 'text-amber-600' : 'text-emerald-600'}`}>
                {product.stock}
              </span>
            ),
          },
          {
              key: 'id',
              label: 'Actions',
              align: 'right' as const,
              render: (productId: string) => (
                <div className="justify-end flex items-center gap-2">
                  <IconButton icon={ICONS.View} variant="primary" title="View product details" onClick={(e) => { e.stopPropagation(); setViewProduct(products.find(product => product.id === productId) || null); }} />
                  {canEditProducts && (
                    <IconButton
                      icon={ICONS.Edit}
                      variant="primary"
                      title="Edit"
                      onClick={(e) => {
                        e.stopPropagation();
                        navigate(`/products/edit/${productId}`, { state: buildHistoryBackState(location) });
                      }}
                    />
                  )}
                  {canCreateProducts && (
                    <IconButton
                      icon={ICONS.Duplicate}
                      variant="primary"
                      title="Duplicate"
                      onClick={(e) => {
                        e.stopPropagation();
                        handleDuplicate(productId);
                      }}
                    />
                  )}
                  {canDeleteProducts && (
                    <IconButton
                      icon={ICONS.Delete}
                      variant="danger"
                      title="Delete"
                      onClick={(e) => {
                        e.stopPropagation();
                        handleDelete(productId);
                      }}
                    />
                  )}
                </div>
              ),
          },
        ]}
        data={filteredProducts}
        loading={!canLoadProducts || isFetching}
        emptyMessage={`No ${productPlural.toLowerCase()} found`}
        mobileEmptyState={{
          entityName: productLabel.toLowerCase(),
          entityPlural: productPlural.toLowerCase(),
          onCreate: canCreateProducts ? () => navigate('/products/new', { state: buildHistoryBackState(location) }) : undefined,
        }}
      />
      <Pagination
        page={effectivePage}
        totalPages={totalPages}
        pageSize={pageSize}
        totalItems={total}
        itemLabel={productPlural.toLowerCase()}
        onPageChange={(p) => setPage(p)}
        disabled={isFetching}
      />
      {previewImage && (
        <div
          className="fixed inset-0 z-[100] flex items-center justify-center bg-black/80 p-3 sm:p-6"
          role="dialog"
          aria-modal="true"
          aria-label={previewImage.alt}
          onClick={() => setPreviewImage(null)}
        >
          <button
            type="button"
            className="absolute right-3 top-3 flex h-11 w-11 items-center justify-center rounded-full bg-white/15 text-3xl leading-none text-white hover:bg-white/25 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
            aria-label="Close image preview"
            onClick={() => setPreviewImage(null)}
          >
            ×
          </button>
          <img
            src={previewImage.src}
            alt={previewImage.alt}
            className="max-h-[90dvh] max-w-full rounded-md object-contain sm:max-h-[92dvh]"
            onClick={(event) => event.stopPropagation()}
          />
        </div>
      )}
      {viewProduct && (
        <div className="fixed inset-0 z-[110] flex items-center justify-center bg-slate-950/45 p-4" role="dialog" aria-modal="true" aria-labelledby="product-details-title" onClick={() => setViewProduct(null)}>
          <section className="max-h-[90vh] w-full max-w-3xl overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={event => event.stopPropagation()}>
            <header className="flex items-start justify-between border-b border-slate-200 px-6 py-5"><div><p className="text-xs font-semibold uppercase tracking-[0.16em] text-slate-500">Product record</p><h2 id="product-details-title" className="mt-1 text-xl font-semibold text-slate-900">{viewProduct.name}</h2></div><button type="button" aria-label="Close product details" onClick={() => setViewProduct(null)} className="rounded-lg px-3 py-1 text-2xl leading-none text-slate-500 hover:bg-slate-100">×</button></header>
            <div className="max-h-[calc(90vh-86px)] space-y-6 overflow-y-auto px-6 py-5">
              <div className="grid grid-cols-2 gap-x-8 gap-y-4 sm:grid-cols-3">{[['SKU', viewProduct.sku || '—'], ['Slug', viewProduct.slug || '—'], ['Category', viewProduct.category || '—'], ['Unit', units.find(unit => unit.id === viewProduct.unitId)?.name || '—'], ['Sale price', formatCurrency(viewProduct.salePrice)], ['Purchase price', formatCurrency(viewProduct.purchasePrice)], ['Stock', String(viewProduct.stock)], ['Manufacturer', viewProduct.manufacturer || '—'], ['Batch / lot', viewProduct.batchLotNumber || '—'], ['Expiry date', viewProduct.expiryDate || '—']].map(([label, value]) => <div key={label}><p className="text-xs font-medium text-slate-500">{label}</p><p className="mt-1 text-sm font-semibold text-slate-800">{value}</p></div>)}</div>
              {viewProduct.image && <img src={viewProduct.image} alt={viewProduct.name} className="h-48 w-full rounded-xl bg-slate-50 object-contain" />}
              <section><h3 className="text-sm font-semibold text-slate-900">Description</h3><p className="mt-2 whitespace-pre-wrap text-sm leading-6 text-slate-600">{viewProduct.description?.trim() || 'No description added.'}</p></section>
              <section><h3 className="text-sm font-semibold text-slate-900">Gallery</h3>{viewProduct.gallery?.length ? <div className="mt-3 flex flex-wrap gap-3">{viewProduct.gallery.map((url, index) => <img key={`${url}-${index}`} src={url} alt={`${viewProduct.name}, image ${index + 1}`} className="h-24 w-24 rounded-xl border border-slate-200 object-cover" />)}</div> : <p className="mt-2 text-sm text-slate-500">No gallery images.</p>}</section>
              {viewProduct.dynamicPricing && <section><h3 className="text-sm font-semibold text-slate-900">Quantity pricing</h3><pre className="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs leading-5 text-slate-600">{viewProduct.dynamicPricing}</pre></section>}
              {viewProduct.sofaCoverPricing && <section><h3 className="text-sm font-semibold text-slate-900">Service pricing</h3><pre className="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs leading-5 text-slate-600">{viewProduct.sofaCoverPricing}</pre></section>}
              {viewProduct.recommendedDoseSequence && <section><h3 className="text-sm font-semibold text-slate-900">Recommended dosage schedule</h3><pre className="mt-2 overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs leading-5 text-slate-600">{viewProduct.recommendedDoseSequence}</pre></section>}
              {viewProduct.notes && <section><h3 className="text-sm font-semibold text-slate-900">Notes</h3><p className="mt-2 whitespace-pre-wrap text-sm leading-6 text-slate-600">{viewProduct.notes}</p></section>}
            </div>
          </section>
        </div>
      )}
    </div>
  );
};

export default Products;
