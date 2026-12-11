
import React, { useState, useMemo } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import { Plus, Trash2 } from 'lucide-react';
import { db } from '../db';
import { Product, DynamicPricingRule, UserRole, isEmployeeRole, VaccineDosageRule, VaccineScheduleRule } from '../types';
import { Button, NumericInput } from '../components';
import { theme } from '../theme';
import { compressImage } from '../utils';
import { useProduct, useCategories, useUnits } from '../src/hooks/useQueries';
import { useCreateProduct, useUpdateProduct } from '../src/hooks/useMutations';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { getBusinessTerminology } from '../src/utils/businessMode';
import { getPreservedRouteState } from '../src/utils/navigation';

function slugify(text: string): string {
  return text
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

type SofaCoverPricing = {
  sofaCover: { perSeat: number; perFoam: number };
  teaTableCover: number;
  stoolCover: number;
  cushions: Array<{ id: string; size: string; price: number }>;
  divanCover: { perSeat: number };
  chairCover: { perSeat: number; perBackrest: number; perSeatAndBackrest: number; perArmchair: number };
};

const createDefaultSofaCoverPricing = (): SofaCoverPricing => ({
  sofaCover: { perSeat: 0, perFoam: 0 },
  teaTableCover: 0,
  stoolCover: 0,
  cushions: [],
  divanCover: { perSeat: 0 },
  chairCover: { perSeat: 0, perBackrest: 0, perSeatAndBackrest: 0, perArmchair: 0 },
});

const parseSofaCoverPricing = (value?: string | null): SofaCoverPricing => {
  const defaults = createDefaultSofaCoverPricing();
  if (!value) return defaults;
  try {
    const parsed = JSON.parse(value) as Partial<SofaCoverPricing>;
    return {
      sofaCover: {
        perSeat: Number(parsed.sofaCover?.perSeat) || 0,
        perFoam: Number(parsed.sofaCover?.perFoam) || 0,
      },
      teaTableCover: Number(parsed.teaTableCover) || 0,
      stoolCover: Number(parsed.stoolCover) || 0,
      cushions: Array.isArray(parsed.cushions) ? parsed.cushions.map((unit: Partial<SofaCoverPricing['cushions'][number]>, index) => ({
        id: unit.id || `cushion-${index}`,
        size: String(unit.size || ''),
        price: Number(unit.price) || 0,
      })) : defaults.cushions,
      divanCover: { perSeat: Number(parsed.divanCover?.perSeat) || 0 },
      chairCover: {
        perSeat: Number(parsed.chairCover?.perSeat) || 0,
        perBackrest: Number(parsed.chairCover?.perBackrest) || 0,
        perSeatAndBackrest: Number(parsed.chairCover?.perSeatAndBackrest) || 0,
        perArmchair: Number(parsed.chairCover?.perArmchair) || 0,
      },
    };
  } catch {
    return defaults;
  }
};

const ProductForm: React.FC = () => {
  const { id } = useParams();
  const navigate = useNavigate();
  const location = useLocation();
  const isEdit = Boolean(id);
  const user = db.currentUser;
  const { canCreateProducts, canEditProducts } = useRolePermissions();
  const { capabilities, settings: capabilitySettings, isLoading: capabilitiesLoading } = useCapabilities();
  const businessMode = capabilitySettings?.businessMode || 'general_retail';
  const isVaccineCenter = businessMode === 'vaccine_center';
  const isSofaCover = businessMode === 'sofa_cover';
  const terminology = getBusinessTerminology(capabilitySettings?.businessMode);

  // Check if Shopify or WooCommerce is enabled
  const showSkuField = useMemo(() => {
    return capabilities.shopify || capabilities.woocommerce;
  }, [capabilities.shopify, capabilities.woocommerce]);

  const handleClose = () => {
    const navState = getPreservedRouteState(location.state);
    if (navState.backMode === 'history' && window.history.length > 1) {
      navigate(-1);
      return;
    }
    navigate(navState.from || '/products');
  };

  // Safety check
  if (!user) {
    return (
      <div className="p-8 text-center">
        <h2 className="text-2xl font-bold text-gray-900 mb-4">Not Authenticated</h2>
        <p className="text-gray-500 mb-6">Please log in first.</p>
        <Button onClick={() => navigate('/login')} variant="primary">Back to Login</Button>
      </div>
    );
  }

  // Restrict employees from editing products
  if (isEdit && !canEditProducts) {
    return (
      <div className="p-8 text-center">
        <h2 className="text-2xl font-bold text-gray-900 mb-4">Access Denied</h2>
        <p className="text-gray-500 mb-6">You don't have permission to edit {terminology.itemsLower}. Contact an administrator for assistance.</p>
        <Button onClick={handleClose} variant="primary">Back to {terminology.items}</Button>
      </div>
    );
  }

  // Restrict users from creating products
  if (!isEdit && !canCreateProducts) {
    return (
      <div className="p-8 text-center">
        <h2 className="text-2xl font-bold text-gray-900 mb-4">Access Denied</h2>
        <p className="text-gray-500 mb-6">You don't have permission to create {terminology.itemsLower}. Contact an administrator for assistance.</p>
        <Button onClick={handleClose} variant="primary">Back to {terminology.items}</Button>
      </div>
    );
  }

  // Query data
  const { data: existingProduct } = useProduct(isEdit ? id : undefined);
  const { data: categories = [], isPending: loadingCategories } = useCategories('Product');
  const { data: units = [] } = useUnits();
  
  // Mutations
  const createMutation = useCreateProduct();
  const updateMutation = useUpdateProduct();

  // Form state
  const [form, setForm] = useState<Partial<Product>>({
    name: '',
    slug: '',
    sku: '',
    category: '',
    image: '',
    unitId: undefined,
    salePrice: 0,
    purchasePrice: 0,
    stock: 0,
    manufacturer: '',
    batchLotNumber: '',
    expiryDate: '',
    recommendedDoseSequence: '',
    notes: '',
  });
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [slugTouched, setSlugTouched] = useState(false);

  // Dynamic pricing state
  const [dynamicPricingEnabled, setDynamicPricingEnabled] = useState(false);
  const [pricingRules, setPricingRules] = useState<DynamicPricingRule[]>([]);
  const [dosageRules, setDosageRules] = useState<VaccineDosageRule[]>([]);
  const [scheduleRules, setScheduleRules] = useState<VaccineScheduleRule[]>([]);
  const [sofaCoverPricing, setSofaCoverPricing] = useState<SofaCoverPricing>(createDefaultSofaCoverPricing);
  const hasIncompleteCushionPricing = isSofaCover && sofaCoverPricing.cushions.some(unit => !unit.size.trim() || !Number.isFinite(unit.price) || unit.price < 0);

  // Determine if selected unit allows fractional stock
  const selectedUnit = useMemo(() => units.find(u => u.id === form.unitId), [units, form.unitId]);
  const allowDecimals = selectedUnit?.isFraction ?? true;

  // Dynamic pricing validation
  const pricingValidation = useMemo(() => {
    if (!dynamicPricingEnabled || pricingRules.length === 0) return { valid: true, error: null };

    // Check for incomplete rules
    for (const rule of pricingRules) {
      if (!rule.operator || rule.quantity <= 0 || !rule.action || rule.amount <= 0) {
        return { valid: false, error: 'All pricing rules must be complete (operator, quantity, action, and amount are required).' };
      }
    }

    // Check for contradictions: same operator and quantity with different actions or amounts
    const seen = new Map<string, DynamicPricingRule>();
    for (const rule of pricingRules) {
      const key = `${rule.operator}-${rule.quantity}`;
      const existing = seen.get(key);
      if (existing) {
        if (existing.action !== rule.action || existing.amount !== rule.amount) {
          return { valid: false, error: `Contradictory rules found: multiple rules for quantity ${rule.operator} ${rule.quantity} with different outcomes.` };
        }
      } else {
        seen.set(key, rule);
      }
    }

    return { valid: true, error: null };
  }, [dynamicPricingEnabled, pricingRules]);

  const dosageValidation = useMemo(() => {
    if (!isVaccineCenter || dosageRules.length === 0) return { valid: true, error: null };
    for (const rule of dosageRules) {
      const schedule = scheduleRules.find(item => item.dosageRuleId === rule.id);
      if (rule.ageFrom === '' || rule.ageFrom < 0 || rule.dosageCount < 1 || (rule.operator === 'between' && (rule.ageTo === undefined || rule.ageTo === '' || rule.ageTo < rule.ageFrom)) || (rule.hasBoosterDose && (schedule?.boosterInterval === undefined || schedule.boosterInterval === '' || schedule.boosterInterval < 0))) {
        return { valid: false, error: 'All dosage rules must have valid ages and at least one dosage.' };
      }
    }
    return { valid: true, error: null };
  }, [dosageRules, isVaccineCenter, scheduleRules]);

  // Check if save should be disabled
  const isSaveDisabled = saving || (dynamicPricingEnabled && !pricingValidation.valid) || (isVaccineCenter && !dosageValidation.valid) || hasIncompleteCushionPricing;

  // Initialize form with existing product data when loaded
  React.useEffect(() => {
    if (existingProduct) {
      setForm(existingProduct);
      if (existingProduct.slug) {
        setSlugTouched(true);
      }
      setSofaCoverPricing(parseSofaCoverPricing(existingProduct.sofaCoverPricing));
      // Parse dynamic pricing if exists
      if (existingProduct.dynamicPricing) {
        try {
          const rules = JSON.parse(existingProduct.dynamicPricing);
          if (Array.isArray(rules) && rules.length > 0) {
            setDynamicPricingEnabled(true);
            setPricingRules(rules);
          }
        } catch {
          // Ignore invalid JSON
        }
      }
      if (existingProduct.recommendedDoseSequence) {
        try {
          const saved = JSON.parse(existingProduct.recommendedDoseSequence);
          if (Array.isArray(saved?.dosageRules)) setDosageRules(saved.dosageRules);
          if (Array.isArray(saved?.scheduleRules)) setScheduleRules(saved.scheduleRules);
        } catch {
          // Ignore legacy plain-text values
        }
      }
    }
  }, [existingProduct]);

  React.useEffect(() => {
    setScheduleRules(previous => dosageRules.map(rule => {
      const existing = previous.find(schedule => schedule.dosageRuleId === rule.id);
      return {
        dosageRuleId: rule.id,
        intervals: Array.from({ length: rule.dosageCount }, (_, index) => existing?.intervals[index] ?? (index === 0 ? 0 : 1)),
        boosterInterval: rule.hasBoosterDose ? (existing?.boosterInterval ?? '') : undefined,
      };
    }));
  }, [dosageRules]);

  const handleFileUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    try {
      const compressed = await compressImage(file, { maxWidth: 1200, maxHeight: 1200, quality: 0.82 });
      setForm((prev) => ({ ...prev, image: compressed }));
    } catch {
      const reader = new FileReader();
      reader.onload = () => setForm((prev) => ({ ...prev, image: reader.result as string }));
      reader.readAsDataURL(file);
    }
  };

  const handleGalleryUpload = async (index: number, file?: File) => {
    if (!file) return;
    let imageData: string;
    try {
      imageData = await compressImage(file, { maxWidth: 1200, maxHeight: 1200, quality: 0.82 });
    } catch {
      imageData = await new Promise<string>((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => typeof reader.result === 'string' ? resolve(reader.result) : reject(new Error('Could not read image'));
        reader.onerror = () => reject(new Error('Could not read image'));
        reader.readAsDataURL(file);
      });
    }
    setForm(previous => {
      const gallery = [...(previous.gallery || [])];
      gallery[index] = imageData;
      return { ...previous, gallery };
    });
  };

  const handleSave = async () => {
    if (hasIncompleteCushionPricing) {
      setError('Enter a size for each cushion price or remove the empty row.');
      return;
    }
    if (!form.name || !form.category) {
      setError('Name and category are required');
      return;
    }

      const shouldUpdateSlug = !isEdit || Boolean(
        existingProduct &&
        form.slug !== existingProduct.slug &&
        (slugTouched || form.name !== existingProduct.name)
      );

    setSaving(true);
    setError(null);

    try {
      const productData: Omit<Product, 'id'> = {
        name: form.name || '',
        slug: shouldUpdateSlug && form.slug ? slugify(form.slug) : undefined,
        sku: showSkuField ? (form.sku?.trim() || undefined) : undefined,
        category: form.category || '',
        image: form.image || '/uploads/Empty_product.png',
        description: form.description || '',
        gallery: (form.gallery || []).filter(Boolean),
        unitId: form.unitId || undefined,
        salePrice: form.salePrice || 0,
        purchasePrice: form.purchasePrice || 0,
        stock: Math.max(0, Number(form.stock || 0)),
        dynamicPricing: dynamicPricingEnabled && pricingRules.length > 0
          ? JSON.stringify(pricingRules)
          : undefined,
        ...(isSofaCover ? { sofaCoverPricing: JSON.stringify(sofaCoverPricing) } : {}),
        ...(isVaccineCenter ? {
          manufacturer: null,
          batchLotNumber: form.batchLotNumber || null,
          expiryDate: form.expiryDate || null,
          recommendedDoseSequence: dosageRules.length > 0
            ? JSON.stringify({ dosageRules, scheduleRules })
            : null,
          notes: form.notes || null,
        } : {}),
      };

      if (isEdit) {
        await updateMutation.mutateAsync({ id: id!, updates: productData });
        handleClose();
      } else {
        // Trigger mutation and navigate immediately (don't wait for background tasks)
        createMutation.mutateAsync(productData as any).then(
          () => {
            handleClose();
          },
          (err) => {
            setSaving(false);
            setError(err instanceof Error ? err.message : `Failed to create ${terminology.itemLower}`);
          }
        );
      }
    } catch (err) {
      console.error(`Failed to save ${terminology.itemLower}:`, err);
      setError(err instanceof Error ? err.message : `Failed to save ${terminology.itemLower}`);
      setSaving(false);
    }
  };

  // Dynamic pricing helpers
  const addPricingRule = () => {
    setPricingRules(prev => [...prev, {
      id: Date.now().toString() + Math.random().toString(36).slice(2, 8),
      operator: '=',
      quantity: 0,
      action: 'discount',
      amount: 0,
    }]);
  };

  const updatePricingRule = (id: string, updates: Partial<DynamicPricingRule>) => {
    setPricingRules(prev => prev.map(rule =>
      rule.id === id ? { ...rule, ...updates } : rule
    ));
  };

  const removePricingRule = (id: string) => {
    setPricingRules(prev => prev.filter(rule => rule.id !== id));
  };

  const addDosageRule = () => {
    setDosageRules(prev => [...prev, {
      id: Date.now().toString() + Math.random().toString(36).slice(2, 8),
      operator: '<',
      ageFrom: '',
      dosageCount: 1,
    }]);
  };

  const updateDosageRule = (id: string, updates: Partial<VaccineDosageRule>) => {
    setDosageRules(prev => prev.map(rule => rule.id === id ? { ...rule, ...updates } : rule));
  };

  const removeDosageRule = (id: string) => {
    setDosageRules(prev => prev.filter(rule => rule.id !== id));
  };

  const updateScheduleInterval = (dosageRuleId: string, index: number, value: number) => {
    setScheduleRules(previous => previous.map(schedule => schedule.dosageRuleId === dosageRuleId
      ? { ...schedule, intervals: schedule.intervals.map((interval, intervalIndex) => intervalIndex === index ? Math.max(0, value) : interval) }
      : schedule));
  };

  const updateBoosterInterval = (dosageRuleId: string, value: number | '') => {
    setScheduleRules(previous => previous.map(schedule => schedule.dosageRuleId === dosageRuleId
      ? { ...schedule, boosterInterval: value === '' ? '' : Math.max(0, value) }
      : schedule));
  };

  return (
    <div className="max-w-3xl mx-auto space-y-6">
      <div className="flex items-center justify-between">
        <h2 className="text-2xl font-bold text-gray-900">{isEdit ? `Edit ${terminology.item}` : `Add ${terminology.item}`}</h2>
        <button onClick={handleClose} className="px-4 py-2 border rounded-xl text-gray-500 font-bold bg-white hover:bg-gray-50">
          Cancel
        </button>
      </div>

      <div className="bg-white p-8 rounded-lg border border-gray-100 shadow-sm space-y-6">
        <div className="flex flex-col md:flex-row gap-6">
          <div className="flex-1 space-y-1">
            <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">{terminology.item} Name</label>
            <input
              type="text"
              className={`w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82]`}
              value={form.name}
              onChange={e => setForm({...form, name: e.target.value})}
              onBlur={() => {
                if (!slugTouched && form.name) {
                  setForm(prev => ({ ...prev, slug: slugify(prev.name || '') }));
                }
              }}
              placeholder={isVaccineCenter ? 'e.g. AstraZeneca COVID-19' : 'e.g. Cotton Polo T-Shirt'}
            />
          </div>
          <div className="flex-1 space-y-1">
            <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">Category</label>
            <select
              className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-emerald-500"
              value={form.category}
              onChange={e => setForm({...form, category: e.target.value})}
              disabled={loadingCategories}
            >
              <option value="">{loadingCategories ? 'Loading...' : 'Select Category...'}</option>
              {categories.map(c => <option key={c.id} value={c.name}>{c.name}</option>)}
            </select>
          </div>
        </div>

        {isVaccineCenter && (
          <div className="grid gap-4 md:grid-cols-2 border-t pt-6">
            <label className="space-y-1">
              <span className="text-xs font-bold text-gray-400 uppercase tracking-widest">Batch/Lot Number</span>
              <input type="text" className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82]" value={form.batchLotNumber || ''} onChange={e => setForm({ ...form, batchLotNumber: e.target.value })} />
            </label>
            <label className="space-y-1">
              <span className="text-xs font-bold text-gray-400 uppercase tracking-widest">Unit</span>
              <select
                className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-emerald-500"
                value={form.unitId || ''}
                onChange={e => setForm({...form, unitId: e.target.value || undefined})}
              >
                <option value="">No Unit</option>
                {units.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select>
            </label>
            <label className="space-y-1 md:col-span-2">
              <span className="text-xs font-bold text-gray-400 uppercase tracking-widest">Notes</span>
              <textarea className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82]" value={form.notes || ''} onChange={e => setForm({ ...form, notes: e.target.value })} />
            </label>
          </div>
        )}

        {showSkuField && (
          <div className="space-y-1">
            <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">SKU</label>
            <input
              type="text"
              className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82]"
              value={form.sku || ''}
              onChange={e => setForm({ ...form, sku: e.target.value })}
              placeholder="e.g. SHIRT-BLACK-L"
            />
            <p className="text-xs text-gray-400">Shopify uses the SKU to match this {terminology.itemLower} and prevent duplicate imports.</p>
          </div>
        )}

        <div className="space-y-1">
          <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">Slug</label>
          <input
            type="text"
            className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82]"
            value={form.slug || ''}
            onChange={e => {
              setSlugTouched(true);
              setForm({...form, slug: e.target.value});
            }}
            placeholder="auto-generated-from-name"
          />
        </div>

        <section className="space-y-2 border-t border-gray-100 pt-5">
          <label htmlFor="product-description" className="text-xs font-bold text-gray-400 uppercase tracking-widest">Description</label>
          <textarea id="product-description" rows={7} value={form.description || ''} onChange={event => setForm(previous => ({ ...previous, description: event.target.value }))} placeholder={`Describe this ${terminology.itemLower}, including useful details for customers.`} className="w-full resize-y rounded-xl border border-gray-200 bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-800 focus:border-emerald-500 focus:outline-none focus:ring-2 focus:ring-emerald-100" />
        </section>

        <section className="space-y-3 border-t border-gray-100 pt-5">
          <div><h3 className="text-xs font-bold uppercase tracking-widest text-gray-400">Product gallery</h3><p className="mt-1 text-xs text-gray-500">Add up to six square images. Select a tile to replace its image.</p></div>
          <div className="flex flex-wrap gap-3">
            {Array.from({ length: 6 }, (_, index) => (
              <label key={index} className="group relative flex h-20 w-20 cursor-pointer items-center justify-center overflow-hidden rounded-xl border border-dashed border-gray-300 bg-gray-50 transition hover:border-emerald-500 hover:bg-emerald-50">
                {form.gallery?.[index] ? <img src={form.gallery[index]} alt={`Product gallery image ${index + 1}`} className="h-full w-full object-cover" /> : <span className="text-2xl font-light text-gray-300">+</span>}
                <input type="file" accept="image/*" className="sr-only" onChange={event => { void handleGalleryUpload(index, event.target.files?.[0]); event.currentTarget.value = ''; }} />
              </label>
            ))}
          </div>
        </section>

        {!isVaccineCenter && (
          <div className="flex flex-col md:flex-row gap-6">
            <div className="flex-1 space-y-1">
              <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">Unit</label>
              <select
                className="w-full px-4 py-3 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-emerald-500"
                value={form.unitId || ''}
                onChange={e => setForm({...form, unitId: e.target.value || undefined})}
              >
                <option value="">No Unit</option>
                {units.map(u => <option key={u.id} value={u.id}>{u.name}</option>)}
              </select>
            </div>
            <div className="flex-1" />
          </div>
        )}

        <div className="space-y-1">
            <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">{terminology.item} Image</label>
          <div className="flex items-center gap-6">
            <div className="w-24 h-24 rounded-lg border border-dashed border-gray-300 flex items-center justify-center overflow-hidden bg-gray-50">
              {form.image ? (
                <img src={form.image} className="w-full h-full object-cover" />
              ) : (
                <span className="text-gray-300 text-xs text-center p-2">No image</span>
              )}
            </div>
            <div className="flex-1">
              <input 
                type="file" 
                id="product-image"
                className="hidden"
                onChange={handleFileUpload}
              />
              <label 
                htmlFor="product-image"
                className="inline-block px-6 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold rounded-xl cursor-pointer transition-all"
              >
                Upload File
              </label>
              <p className="text-[10px] text-gray-400 mt-2 font-medium">Recommended size: 500x500px. JPG, PNG supported.</p>
            </div>
          </div>
        </div>

        {!isSofaCover && (
          <div className="flex flex-col md:flex-row gap-6">
            <div className="flex-1 space-y-1">
              <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">Sale Price (BDT)</label>
              <NumericInput
                value={form.salePrice}
                onChange={value => setForm({...form, salePrice: value})}
                className="bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3"
                allowDecimals={true}
                decimalPlaces={2}
              />
            </div>
            <div className="flex-1 space-y-1">
              <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">Purchase Price (BDT)</label>
              <NumericInput
                value={form.purchasePrice}
                onChange={value => setForm({...form, purchasePrice: value})}
                className="bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] text-gray-600 px-4 py-3"
                allowDecimals={true}
                decimalPlaces={2}
              />
            </div>
          </div>
        )}

        <div className="flex flex-col md:flex-row gap-6">
          <div className="flex-1 space-y-1">
            <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">
              {isEdit ? 'Stock' : 'Opening Stock'} ({selectedUnit?.name || 'unit'})
            </label>
            <NumericInput
              value={form.stock ?? 0}
              onChange={value => setForm({ ...form, stock: Math.max(0, value) })}
              className="bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3"
              allowDecimals={allowDecimals}
            />
          </div>
        </div>

        {isSofaCover && (
          <section className="space-y-6 border-t border-gray-100 pt-6">
            <h3 className="text-sm font-bold text-gray-700">Price</h3>

            <div className="max-w-xl space-y-1">
              <label className="text-xs font-bold text-gray-400 uppercase tracking-widest">Purchase Price (BDT)</label>
              <div className="flex items-center gap-3">
                <NumericInput
                  value={form.purchasePrice}
                  onChange={value => setForm({ ...form, purchasePrice: value })}
                  className="min-w-0 flex-1 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] text-gray-600 px-4 py-3"
                  allowDecimals={true}
                  decimalPlaces={2}
                />
                <span className="shrink-0 text-sm font-semibold text-gray-500">per {selectedUnit?.name || 'unit'}</span>
              </div>
            </div>

            <div className="space-y-3">
              <h4 className="text-xs font-bold uppercase tracking-widest text-gray-500">Sofa Cover</h4>
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="space-y-1 text-xs font-bold text-gray-500">
                  Per Seat (BDT)
                  <NumericInput value={sofaCoverPricing.sofaCover.perSeat} onChange={value => setSofaCoverPricing(previous => ({ ...previous, sofaCover: { ...previous.sofaCover, perSeat: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                </label>
                <label className="space-y-1 text-xs font-bold text-gray-500">
                  Per Foam (BDT)
                  <NumericInput value={sofaCoverPricing.sofaCover.perFoam} onChange={value => setSofaCoverPricing(previous => ({ ...previous, sofaCover: { ...previous.sofaCover, perFoam: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                </label>
              </div>
            </div>

            <div className="space-y-3">
              <h4 className="text-xs font-bold uppercase tracking-widest text-gray-500">Tea table Cover</h4>
              <label className="block max-w-xl space-y-1 text-xs font-bold text-gray-500">
                Price (BDT)
                <NumericInput value={sofaCoverPricing.teaTableCover} onChange={value => setSofaCoverPricing(previous => ({ ...previous, teaTableCover: value }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
              </label>
            </div>

            <div className="space-y-3">
              <h4 className="text-xs font-bold uppercase tracking-widest text-gray-500">Stool Cover</h4>
              <label className="block max-w-xl space-y-1 text-xs font-bold text-gray-500">
                Price (BDT)
                <NumericInput value={sofaCoverPricing.stoolCover} onChange={value => setSofaCoverPricing(previous => ({ ...previous, stoolCover: value }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
              </label>
            </div>

            <div className="space-y-3">
              <div className="flex items-center justify-between gap-3">
                <h4 className="text-xs font-bold uppercase tracking-widest text-gray-500">Cushion</h4>
                <button type="button" onClick={() => setSofaCoverPricing(previous => ({ ...previous, cushions: [...previous.cushions, { id: `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`, size: '', price: 0 }] }))} className="inline-flex items-center gap-1.5 text-sm font-semibold text-blue-700 hover:text-blue-800">
                  <Plus size={16} aria-hidden="true" /> Add size
                </button>
              </div>
              {sofaCoverPricing.cushions.map(unit => (
                <div key={unit.id} className="grid gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] sm:items-end">
                  <label className="space-y-1 text-xs font-bold text-gray-500">
                    Size
                    <input type="text" value={unit.size} onChange={event => setSofaCoverPricing(previous => ({ ...previous, cushions: previous.cushions.map(item => item.id === unit.id ? { ...item, size: event.target.value } : item) }))} className="w-full rounded-xl border bg-white px-4 py-3 text-sm font-normal text-gray-900 focus:ring-2 focus:ring-[#3c5a82]" placeholder="Enter cushion size" />
                  </label>
                  <label className="space-y-1 text-xs font-bold text-gray-500">
                    Price (BDT)
                    <NumericInput value={unit.price} onChange={value => setSofaCoverPricing(previous => ({ ...previous, cushions: previous.cushions.map(item => item.id === unit.id ? { ...item, price: value } : item) }))} className="w-full bg-white border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                  </label>
                  <button type="button" title="Remove cushion size" aria-label="Remove cushion size" onClick={() => setSofaCoverPricing(previous => ({ ...previous, cushions: previous.cushions.filter(item => item.id !== unit.id) }))} className="flex h-11 w-11 items-center justify-center rounded-lg text-red-600 hover:bg-red-50">
                    <Trash2 size={18} aria-hidden="true" />
                  </button>
                </div>
              ))}
            </div>

            <div className="space-y-3">
              <h4 className="text-xs font-bold uppercase tracking-widest text-gray-500">Divan Cover</h4>
              <label className="block max-w-xl space-y-1 text-xs font-bold text-gray-500">
                Per Seat (BDT)
                <NumericInput value={sofaCoverPricing.divanCover.perSeat} onChange={value => setSofaCoverPricing(previous => ({ ...previous, divanCover: { ...previous.divanCover, perSeat: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
              </label>
            </div>

            <div className="space-y-3">
              <h4 className="text-xs font-bold uppercase tracking-widest text-gray-500">Chair Cover</h4>
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="space-y-1 text-xs font-bold text-gray-500">
                  Per Seat (BDT)
                  <NumericInput value={sofaCoverPricing.chairCover.perSeat} onChange={value => setSofaCoverPricing(previous => ({ ...previous, chairCover: { ...previous.chairCover, perSeat: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                </label>
                <label className="space-y-1 text-xs font-bold text-gray-500">
                  Per Backrest (BDT)
                  <NumericInput value={sofaCoverPricing.chairCover.perBackrest} onChange={value => setSofaCoverPricing(previous => ({ ...previous, chairCover: { ...previous.chairCover, perBackrest: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                </label>
                <label className="space-y-1 text-xs font-bold text-gray-500">
                  Per Seat + Backrest (BDT)
                  <NumericInput value={sofaCoverPricing.chairCover.perSeatAndBackrest} onChange={value => setSofaCoverPricing(previous => ({ ...previous, chairCover: { ...previous.chairCover, perSeatAndBackrest: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                </label>
                <label className="space-y-1 text-xs font-bold text-gray-500">
                  Per Armchair (BDT)
                  <NumericInput value={sofaCoverPricing.chairCover.perArmchair} onChange={value => setSofaCoverPricing(previous => ({ ...previous, chairCover: { ...previous.chairCover, perArmchair: value } }))} className="w-full bg-gray-50 border rounded-xl focus:ring-2 focus:ring-[#3c5a82] px-4 py-3" allowDecimals decimalPlaces={2} />
                </label>
              </div>
            </div>
          </section>
        )}

        {isVaccineCenter && (
          <div className="space-y-4 border-t pt-6">
            <div>
              <h3 className="text-sm font-bold text-gray-700">Recommended Dose</h3>
              <p className="text-xs text-gray-500 mt-1">Set the age rules and number of doses.</p>
            </div>

            {dosageRules.map(rule => (
              <div key={rule.id} className="flex flex-wrap items-center gap-2 bg-gray-50 border border-gray-200 rounded-xl p-3">
                <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 text-sm font-bold text-gray-600">If age</span>
                <select
                  value={rule.operator}
                  onChange={e => updateDosageRule(rule.id, { operator: e.target.value as VaccineDosageRule['operator'] })}
                  className="bg-white border border-gray-200 rounded-full px-3 py-1.5 text-sm font-bold focus:ring-2 focus:ring-[#3c5a82] cursor-pointer"
                >
                  <option value="&lt;">&lt;</option>
                  <option value="&gt;">&gt;</option>
                  <option value="between">between</option>
                </select>
                <input
                  type="number"
                  min="0"
                  value={rule.ageFrom}
                  onChange={e => updateDosageRule(rule.id, { ageFrom: e.target.value === '' ? '' : Number(e.target.value) })}
                  className="w-16 bg-white border border-gray-200 rounded-full px-2 py-1.5 text-sm font-bold text-center"
                  aria-label="Starting age"
                />
                {rule.operator === 'between' && (
                  <>
                    <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 text-sm font-bold text-gray-600">and</span>
                    <input
                      type="number"
                      min={rule.ageFrom === '' ? undefined : rule.ageFrom}
                      value={rule.ageTo ?? ''}
                      onChange={e => updateDosageRule(rule.id, { ageTo: e.target.value === '' ? '' : Number(e.target.value) })}
                      className="w-16 bg-white border border-gray-200 rounded-full px-2 py-1.5 text-sm font-bold text-center"
                      aria-label="Ending age"
                    />
                  </>
                )}
                <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 text-sm font-bold text-gray-600">number of dosage =</span>
                <input
                  type="number"
                  min="1"
                  step="1"
                  value={rule.dosageCount}
                  onChange={e => updateDosageRule(rule.id, { dosageCount: Math.max(1, Number(e.target.value) || 1) })}
                  className="w-16 bg-white border border-gray-200 rounded-full px-2 py-1.5 text-sm font-bold text-center"
                  aria-label="Number of dosage"
                />
                <div className="basis-full flex items-center gap-2 pt-1">
                  <input
                    id={`booster-dose-${rule.id}`}
                    type="checkbox"
                    checked={rule.hasBoosterDose ?? false}
                    onChange={e => updateDosageRule(rule.id, { hasBoosterDose: e.target.checked })}
                    className="w-4 h-4 rounded border-gray-300 text-[#3c5a82] focus:ring-[#3c5a82]"
                  />
                  <label htmlFor={`booster-dose-${rule.id}`} className="text-sm font-bold text-gray-600">Has booster dose</label>
                  <button type="button" onClick={() => removeDosageRule(rule.id)} className="ml-auto text-gray-400 hover:text-red-500 transition-colors" aria-label="Remove dosage rule">×</button>
                </div>
              </div>
            ))}

            <button
              type="button"
              onClick={addDosageRule}
              className="inline-flex items-center gap-2 px-4 py-2 text-sm font-bold text-[#3c5a82] bg-[#ebf4ff] rounded-xl hover:bg-[#d4e8ff] transition-colors"
            >
              + Add Dosage Rule
            </button>

            {dosageRules.length > 0 && (
              <div className="space-y-3 border-t pt-4">
                <div>
                  <h3 className="text-sm font-bold text-gray-700">Schedule</h3>
                  <p className="text-xs text-gray-500 mt-1">Each division corresponds to one dosage rule.</p>
                </div>
                {dosageRules.map((rule, ruleIndex) => {
                  const schedule = scheduleRules.find(item => item.dosageRuleId === rule.id);
                  return (
                    <div key={rule.id} className="space-y-2 bg-gray-50 border border-gray-200 rounded-xl p-3">
                      <div className="text-xs font-bold text-gray-400 uppercase tracking-widest">Rule {ruleIndex + 1}</div>
                      {schedule?.intervals.map((interval, doseIndex) => (
                        <div key={`${rule.id}-${doseIndex}`} className="flex flex-wrap items-center gap-2 text-sm">
                          <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">Dose {doseIndex + 1} =&gt;</span>
                          {doseIndex === 0 ? (
                            <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">Day 0</span>
                          ) : (
                            <>
                              <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">After</span>
                              <input
                                type="number"
                                min="0"
                                value={interval}
                                onChange={e => updateScheduleInterval(rule.id, doseIndex, Number(e.target.value))}
                                className="w-16 bg-white border border-gray-200 rounded-full px-2 py-1.5 font-bold text-center"
                                aria-label={`Months after dose ${doseIndex}`}
                              />
                              <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">months</span>
                            </>
                          )}
                        </div>
                      ))}
                      {rule.hasBoosterDose && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                          <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">Booster dose =&gt;</span>
                          <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">After</span>
                          <input
                            type="number"
                            min="0"
                            value={schedule?.boosterInterval ?? ''}
                            onChange={e => updateBoosterInterval(rule.id, e.target.value === '' ? '' : Number(e.target.value))}
                            className="w-16 bg-white border border-gray-200 rounded-full px-2 py-1.5 font-bold text-center"
                            aria-label={`Booster interval for rule ${ruleIndex + 1}`}
                          />
                          <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 font-bold text-gray-600">months</span>
                        </div>
                      )}
                    </div>
                  );
                })}
              </div>
            )}

            {!dosageValidation.valid && dosageValidation.error && (
              <div className="p-3 bg-red-50 border border-red-200 rounded-lg">
                <p className="text-sm font-medium text-red-600">{dosageValidation.error}</p>
              </div>
            )}
          </div>
        )}

        {/* Dynamic Pricing Section */}
        <div className="space-y-4 border-t pt-6">
          <label className="flex items-center gap-3 cursor-pointer">
            <input
              type="checkbox"
              checked={dynamicPricingEnabled}
              onChange={e => {
                setDynamicPricingEnabled(e.target.checked);
                if (!e.target.checked) {
                  setPricingRules([]);
                }
              }}
              className="w-5 h-5 rounded border-gray-300 text-[#3c5a82] focus:ring-[#3c5a82]"
            />
            <span className="text-sm font-bold text-gray-700">Enable Dynamic Pricing</span>
          </label>

          {dynamicPricingEnabled && (
            <div className="space-y-4 pl-8">
              <p className="text-xs text-gray-500">
                Define pricing rules based on quantity. Rules are checked in order.
              </p>

              {pricingRules.map((rule) => (
                <div key={rule.id} className="flex flex-wrap items-center gap-2 bg-gray-50 border border-gray-200 rounded-xl p-3">
                  {/* Badge 1: "If quantity" (fixed) */}
                  <span className="inline-flex items-center bg-white px-3 py-1.5 rounded-full border border-gray-200 text-sm font-bold text-gray-600">
                    If quantity
                  </span>

                  {/* Badge 2: Operator dropdown */}
                  <select
                    value={rule.operator}
                    onChange={e => updatePricingRule(rule.id, { operator: e.target.value as '=' | '<' | '>' })}
                    className="bg-white border border-gray-200 rounded-full px-3 py-1.5 text-sm font-bold focus:ring-2 focus:ring-[#3c5a82] cursor-pointer"
                  >
                    <option value="=">{'='}</option>
                    <option value="<">{'<'}</option>
                    <option value=">">{'>'}</option>
                  </select>

                  {/* Badge 3: Quantity input */}
                  <span className="inline-flex items-center bg-white px-2 py-1 rounded-full border border-gray-200">
                    <input
                      type="number"
                      value={rule.quantity || ''}
                      onChange={e => updatePricingRule(rule.id, { quantity: Number(e.target.value) })}
                      placeholder="Qty"
                      className="w-16 text-sm font-bold text-center outline-none bg-transparent"
                      min="0"
                    />
                  </span>

                  {/* Badge 4: Action dropdown */}
                  <select
                    value={rule.action}
                    onChange={e => updatePricingRule(rule.id, { action: e.target.value as 'discount' | 'setRate' })}
                    className="bg-white border border-gray-200 rounded-full px-3 py-1.5 text-sm font-bold focus:ring-2 focus:ring-[#3c5a82] cursor-pointer"
                  >
                    <option value="discount">Discount</option>
                    <option value="setRate">Set rate</option>
                  </select>

                  {/* Badge 5: Amount input with BDT sign */}
                  <span className="inline-flex items-center bg-white px-2 py-1 rounded-full border border-gray-200 gap-1">
                    <span className="text-sm font-bold text-gray-500">৳</span>
                    <input
                      type="number"
                      value={rule.amount || ''}
                      onChange={e => updatePricingRule(rule.id, { amount: Number(e.target.value) })}
                      placeholder="Amount"
                      className="w-20 text-sm font-bold text-center outline-none bg-transparent"
                      min="0"
                    />
                  </span>

                  {/* Badge 6: Discount scope dropdown (only for discount action) */}
                  {rule.action === 'discount' && (
                    <select
                      value={rule.discountScope || 'product'}
                      onChange={e => updatePricingRule(rule.id, { discountScope: e.target.value as 'product' | 'order' })}
                      className="bg-white border border-gray-200 rounded-full px-3 py-1.5 text-sm font-bold focus:ring-2 focus:ring-[#3c5a82] cursor-pointer"
                    >
                      <option value="product">Per product</option>
                      <option value="order">Order total</option>
                    </select>
                  )}

                  {/* Delete rule button */}
                  <button
                    type="button"
                    onClick={() => removePricingRule(rule.id)}
                    className="ml-2 text-gray-400 hover:text-red-500 transition-colors"
                  >
                    ×
                  </button>
                </div>
              ))}

              <button
                type="button"
                onClick={addPricingRule}
                className="inline-flex items-center gap-2 px-4 py-2 text-sm font-bold text-[#3c5a82] bg-[#ebf4ff] rounded-xl hover:bg-[#d4e8ff] transition-colors"
              >
                + Add Rule
              </button>

              {/* Validation error */}
              {dynamicPricingEnabled && !pricingValidation.valid && pricingValidation.error && (
                <div className="p-3 bg-red-50 border border-red-200 rounded-lg">
                  <p className="text-sm font-medium text-red-600">{pricingValidation.error}</p>
                </div>
              )}
            </div>
          )}
        </div>

<div className="pt-6 space-y-4">
          {error && (
            <div className="p-4 bg-red-50 border border-red-200 rounded-lg">
              <p className="text-sm font-bold text-red-600">{String(error)}</p>
            </div>
          )}
          <Button
            onClick={handleSave}
            variant="primary"
            size="lg"
            className="w-full"
            disabled={isSaveDisabled}
          >
            {saving ? 'Saving...' : isEdit ? `Update ${terminology.item}` : `Create ${terminology.item}`}
          </Button>
          {dynamicPricingEnabled && !pricingValidation.valid && (
            <p className="text-sm text-red-500 text-center">Please fix the pricing rules above before saving.</p>
          )}
        </div>
      </div>
    </div>
  );
};

export default ProductForm;
