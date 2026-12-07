
import React, { useState, useMemo } from 'react';
import { useSearchParams } from 'react-router-dom';
import type { Account } from '../types';
import { formatCurrency, ICONS } from '../constants';
import { Button, NumericInput, TransferModal } from '../components';
import AccountBalanceAdjustmentModal, { type AccountBalanceAction } from '../components/AccountBalanceAdjustmentModal';
import DynamicFilterBar from '../components/DynamicFilterBar';
import { theme } from '../theme';
import { useAccounts } from '../src/hooks/useQueries';
import { useCreateAccount, useDeleteAccount } from '../src/hooks/useMutations';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { LoadingOverlay } from '../components';
import { useSearch } from '../src/contexts/SearchContext';
import { useRolePermissions } from '../src/hooks/useRolePermissions';
import { useCapabilities } from '../src/hooks/useCapabilities';
import { useSubscriptionReadOnly } from '../src/contexts/SubscriptionReadOnlyContext';
import { WRITE_FREEZE_ENABLED } from '../src/config/incidentMode';
import { decodeDynamicTextFilterValue, encodeDynamicTextFilterValue } from '../utils';

const Banking: React.FC = () => {
  const { data: accounts = [], isLoading } = useAccounts();
  const { searchQuery, setSearchQuery } = useSearch();
  const createAccountMutation = useCreateAccount();
  const deleteAccountMutation = useDeleteAccount();
  const toast = useToastNotifications();
  const { can, canCreateAccounts, canDeleteAccounts } = useRolePermissions();
  const { isReadOnly, showReadOnlyWarning } = useSubscriptionReadOnly();
  const [searchParams, setSearchParams] = useSearchParams();
  const canCreateTransfer = can('transfers.create');
  const { hasSubCapability } = useCapabilities(true);

  const [showAddModal, setShowAddModal] = useState(false);
  const [showTransferModal, setShowTransferModal] = useState(() => searchParams.get('transfer') === 'open');
  const [openAccountMenu, setOpenAccountMenu] = useState<string | null>(null);
  const [balanceAdjustment, setBalanceAdjustment] = useState<{ account: Account; action: AccountBalanceAction } | null>(null);
  const [newAcc, setNewAcc] = useState<{ name: string; type: 'Bank' | 'Cash'; openingBalance: number }>({
    name: '',
    type: 'Bank',
    openingBalance: 0
  });
  const [typeFilter, setTypeFilter] = useState<string>('');
  const [typeNotFilter, setTypeNotFilter] = useState<string>('');
  const [nameFilter, setNameFilter] = useState<string>('');
  const [nameNotFilter, setNameNotFilter] = useState<string>('');
  const [balanceFilter, setBalanceFilter] = useState<{ operator: string; value: string } | null>(null);
  const filteredAccounts = useMemo(() => accounts.filter((account) => {
    const query = searchQuery.trim().toLowerCase();
    if (query && ![
      account.id,
      account.name,
      account.type,
      account.openingBalance,
      account.currentBalance,
    ].some((value) => String(value ?? '').toLowerCase().includes(query))) return false;
    if (typeFilter && account.type !== typeFilter) return false;
    if (typeNotFilter && account.type === typeNotFilter) return false;
    const matchesText = (actual: string, encoded: string) => {
      const normalized = actual.toLowerCase();
      const { contains, value } = decodeDynamicTextFilterValue(encoded);
      const expected = value.toLowerCase();
      return contains ? normalized.includes(expected) : normalized === expected;
    };
    if (nameFilter && !matchesText(account.name, nameFilter)) return false;
    if (nameNotFilter && matchesText(account.name, nameNotFilter)) return false;
    if (balanceFilter && Number.isFinite(Number(balanceFilter.value))) {
      const expected = Number(balanceFilter.value);
      if (balanceFilter.operator === '=' && account.currentBalance !== expected) return false;
      if (balanceFilter.operator === '≠' && account.currentBalance === expected) return false;
      if (balanceFilter.operator === '<' && account.currentBalance >= expected) return false;
      if (balanceFilter.operator === '>' && account.currentBalance <= expected) return false;
    }
    return true;
  }), [accounts, searchQuery, typeFilter, typeNotFilter, nameFilter, nameNotFilter, balanceFilter]);

  const handleAddAccount = async () => {
    if (!newAcc.name) return;
    try {
      await createAccountMutation.mutateAsync({
        name: newAcc.name,
        type: newAcc.type,
        openingBalance: newAcc.openingBalance,
        currentBalance: newAcc.openingBalance
      });
      // Reset form - mutation hook will update the accounts list automatically
      setShowAddModal(false);
      setNewAcc({ name: '', type: 'Bank', openingBalance: 0 });
    } catch (err) {
      console.error('Failed to create account:', err);
      toast.error('Failed to create account. Please try again.');
    }
  };

  const handleDeleteAccount = async (accountId: string) => {
    const account = accounts.find(a => a.id === accountId);
    if (!account) return;

    if (account.currentBalance !== 0) {
      toast.warning(`Cannot delete account "${account.name}" because it has a balance of ৳${account.currentBalance}. Please transfer the balance to another account first.`);
      return;
    }

    if (!confirm(`Are you sure you want to delete the account "${account.name}"?`)) return;

    try {
      await deleteAccountMutation.mutateAsync(accountId);
      // Mutation hook will update the accounts list automatically
      setOpenAccountMenu(null);
    } catch (err) {
      console.error('Failed to delete account:', err);
      toast.error('Failed to delete account. Please try again.');
    }
  };

  const totalBalance = filteredAccounts.reduce((sum, acc) => sum + acc.currentBalance, 0);

  const canAdjustAccountBalance = can('transactions.create') && hasSubCapability('transactions');

  const openBalanceAdjustment = (account: Account, action: AccountBalanceAction) => {
    setOpenAccountMenu(null);
    if (WRITE_FREEZE_ENABLED || isReadOnly) {
      showReadOnlyWarning();
      return;
    }
    setBalanceAdjustment({ account, action });
  };

  const openTransferModal = () => {
    if (WRITE_FREEZE_ENABLED || isReadOnly) {
      showReadOnlyWarning();
      return;
    }
    setShowTransferModal(true);
  };

  const closeTransferModal = () => {
    setShowTransferModal(false);
    if (searchParams.has('transfer')) {
      const nextParams = new URLSearchParams(searchParams);
      nextParams.delete('transfer');
      setSearchParams(nextParams, { replace: true });
    }
  };

  const accountFilterDefinitions = useMemo(() => {
    return [
      {
        type: 'Type',
        operators: ['=', '≠'] as const,
        values: ['Bank', 'Cash'],
      },
      {
        type: 'Name',
        operators: ['=', '≠', 'contains', 'does not contain'] as const,
        allowCustomValue: true,
      },
      {
        type: 'Balance',
        operators: ['=', '≠', '<', '>'] as const,
        valueType: 'number' as const,
        allowCustomValue: true,
      },
    ];
  }, []);

  const initialFilters = useMemo(() => {
    const filters: any[] = [];
    if (typeFilter) filters.push({ id: 'type', type: 'Type', operator: '=', value: typeFilter });
    if (typeNotFilter) filters.push({ id: 'type-not', type: 'Type', operator: '≠', value: typeNotFilter });
    const addName = (id: string, encoded: string, negative = false) => {
      if (!encoded) return;
      const { contains, value } = decodeDynamicTextFilterValue(encoded);
      filters.push({ id, type: 'Name', operator: contains ? (negative ? 'does not contain' : 'contains') : (negative ? '≠' : '='), value });
    };
    addName('name', nameFilter);
    addName('name-not', nameNotFilter, true);
    if (balanceFilter) filters.push({ id: 'balance', type: 'Balance', ...balanceFilter });
    return filters;
  }, [typeFilter, typeNotFilter, nameFilter, nameNotFilter, balanceFilter]);

  return (
    <div className="space-y-6">
      <LoadingOverlay isLoading={isLoading} message="Loading accounts..." />
      <div className="flex flex-col-reverse sm:flex-row sm:items-center justify-between gap-3 sm:gap-4">
        <div className="flex-1 min-w-0">
          <DynamicFilterBar
            filterDefinitions={accountFilterDefinitions}
            initialFilters={initialFilters}
            freeTextLabel="Accounts"
            rawSearchValue={searchQuery}
            rawSearchDebounceMs={0}
            onRawSearchChange={setSearchQuery}
            onApply={(appliedFilters) => {
              const encodeTextValue = (filter: { operator: string; value: string }) => encodeDynamicTextFilterValue(filter.value, filter.operator.includes('contain'));
              const typeFilter = appliedFilters.find((f) => f.type === 'Type' && f.operator === '=');
              const typeNotFilter = appliedFilters.find((f) => f.type === 'Type' && f.operator === '≠');
              setTypeFilter(typeFilter?.value ?? '');
              setTypeNotFilter(typeNotFilter?.value ?? '');

              const nameFilter = appliedFilters.find((f) => f.type === 'Name' && (f.operator === '=' || f.operator === 'contains'));
              const nameNotFilter = appliedFilters.find((f) => f.type === 'Name' && (f.operator === '≠' || f.operator === 'does not contain'));
              setNameFilter(nameFilter ? encodeTextValue(nameFilter) : '');
              setNameNotFilter(nameNotFilter ? encodeTextValue(nameNotFilter) : '');

              const balanceFilter = appliedFilters.find((f) => f.type === 'Balance');
              setBalanceFilter(balanceFilter ? { operator: balanceFilter.operator, value: balanceFilter.value } : null);
            }}
          />
        </div>
        <div className="flex shrink-0 items-center gap-2">
          {canCreateTransfer && hasSubCapability('transfer') && (
            <Button
              onClick={openTransferModal}
              variant="secondary"
              size="md"
              icon={ICONS.Transfer}
              disabled={WRITE_FREEZE_ENABLED || createAccountMutation.isPending}
            >
              Transfer
            </Button>
          )}
          {canCreateAccounts && (
            <Button
              onClick={() => setShowAddModal(true)}
              variant="primary"
              size="md"
              icon={ICONS.Plus}
              mobileFabLabel="Add account"
              disabled={createAccountMutation.isPending}
            >
              Add Account
            </Button>
          )}
        </div>
      </div>
      {/* Summary Card */}
      <div className={`${theme.colors.primary[600]} rounded-xl p-8 text-white shadow-xl shadow-[#0f2f57]/20 relative overflow-hidden`}>
        <div className="relative z-10">
          <p className="text-[#c7dff5] font-medium text-sm mb-1 uppercase tracking-wider">Total Combined Balance</p>
          <h1 className="text-lg font-black">{formatCurrency(totalBalance)}</h1>
          <div className="mt-8 flex gap-6">
            <div>
              <p className="text-[#a8c5e8] text-xs font-bold uppercase">Bank Accounts</p>
              <p className="text-lg font-bold">{accounts.filter(a => a.type === 'Bank').length}</p>
            </div>
            <div className="w-px bg-[#0f2f57]/50 h-10"></div>
            <div>
              <p className="text-[#a8c5e8] text-xs font-bold uppercase">Cash Accounts</p>
              <p className="text-lg font-bold">{accounts.filter(a => a.type === 'Cash').length}</p>
            </div>
          </div>
        </div>
        <div className="absolute top-0 right-0 p-8 opacity-10 pointer-events-none">
          <div className="w-48 h-48 border-[24px] border-white rounded-full"></div>
        </div>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
        {filteredAccounts.map((acc) => (
          <div key={acc.id} className="bg-white p-6 rounded-2xl border border-gray-100 shadow-sm hover:shadow-md transition-shadow group relative">
            <div className="flex justify-between items-start mb-4">
              <div className={`p-3 rounded-xl ${acc.type === 'Bank' ? `bg-[#e6f0ff]` : 'bg-orange-50 text-orange-600'}`}>
                {acc.type === 'Bank' ? ICONS.Banking : ICONS.Banking}
              </div>
              <div className="relative">
                {(canAdjustAccountBalance || canDeleteAccounts) && (
                  <>
                    <button
                      onClick={() => setOpenAccountMenu(openAccountMenu === acc.id ? null : acc.id)}
                      className="text-gray-400 hover:text-gray-600 p-2 hover:bg-gray-100 rounded-lg transition-all"
                      aria-label={`Open actions for ${acc.name}`}
                    >
                      {ICONS.More}
                    </button>
                    {openAccountMenu === acc.id && (
                      <div className="absolute right-0 mt-1 w-44 bg-white border border-gray-100 rounded-lg shadow-lg z-50 py-1">
                        {canAdjustAccountBalance && (
                          <>
                            <button
                              onClick={() => openBalanceAdjustment(acc, 'withdraw')}
                              disabled={WRITE_FREEZE_ENABLED}
                              className="w-full px-4 py-2.5 text-left text-sm font-bold text-orange-700 hover:bg-orange-50 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white flex items-center gap-2"
                            >
                              {ICONS.Minus} Withdraw
                            </button>
                            <button
                              onClick={() => openBalanceAdjustment(acc, 'deposit')}
                              disabled={WRITE_FREEZE_ENABLED}
                              className="w-full px-4 py-2.5 text-left text-sm font-bold text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:text-gray-400 disabled:hover:bg-white flex items-center gap-2"
                            >
                              {ICONS.Plus} Deposit
                            </button>
                          </>
                        )}
                        {canDeleteAccounts && (
                          <div className={canAdjustAccountBalance ? 'mt-1 border-t border-gray-100 pt-1' : ''}>
                            <button
                              onClick={() => handleDeleteAccount(acc.id)}
                              disabled={acc.currentBalance !== 0 || deleteAccountMutation.isPending}
                              className={`w-full text-left px-4 py-2.5 text-sm flex items-center gap-2 font-bold ${
                                acc.currentBalance !== 0 || deleteAccountMutation.isPending
                                  ? 'text-gray-400 cursor-not-allowed'
                                  : 'text-red-600 hover:bg-red-50'
                              }`}
                              title={acc.currentBalance !== 0 ? 'Account must have zero balance to delete' : 'Delete account'}
                            >
                              {ICONS.Delete} Delete
                            </button>
                          </div>
                        )}
                      </div>
                    )}
                  </>
                )}
              </div>
            </div>
            <h3 className="text-lg font-bold text-gray-900">{acc.name}</h3>
            <p className="text-xs text-gray-400 font-medium uppercase tracking-tight mb-4">{acc.type} Account</p>
            <div className="space-y-2 pt-4 border-t border-gray-50">
              <div className="flex justify-between text-sm">
                <span className="text-gray-500">Opening Balance</span>
                <span className="font-semibold text-gray-700">{formatCurrency(acc.openingBalance)}</span>
              </div>
              <div className="flex justify-between items-center pt-2">
                <span className="text-sm font-bold text-gray-900">Current Balance</span>
                <span className={`text-lg font-black`}>{formatCurrency(acc.currentBalance)}</span>
              </div>
            </div>
          </div>
        ))}
      </div>

      {/* Add Account Modal */}
      {showAddModal && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center p-4">
          <div className="fixed inset-0 bg-gray-900/40 backdrop-blur-sm" onClick={() => setShowAddModal(false)}></div>
          <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md relative z-10 animate-in fade-in zoom-in duration-200">
            <div className="p-6 border-b">
              <h3 className="text-xl font-bold text-gray-900">Add New Account</h3>
            </div>
            <div className="p-6 space-y-4">
              <div className="space-y-1">
                <label className="text-sm font-semibold text-gray-700">Account Name</label>
                <input 
                  type="text" 
                  placeholder="e.g. City Bank - 0987" 
                  className="w-full px-4 py-2 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-emerald-500"
                  value={newAcc.name}
                  onChange={e => setNewAcc({...newAcc, name: e.target.value})}
                />
              </div>
              <div className="space-y-1">
                <label className="text-sm font-semibold text-gray-700">Account Type</label>
                <select 
                  className="w-full px-4 py-2 bg-gray-50 border rounded-xl focus:ring-2 focus:ring-emerald-500"
                  value={newAcc.type}
                  onChange={e => setNewAcc({...newAcc, type: e.target.value as 'Bank' | 'Cash'})}
                >
                  <option value="Bank">Bank</option>
                  <option value="Cash">Cash</option>
                </select>
              </div>
              <div className="space-y-1">
                <label className="text-sm font-semibold text-gray-700">Opening Balance</label>
                <NumericInput 
                  value={newAcc.openingBalance}
                  onChange={value => setNewAcc({...newAcc, openingBalance: value})}
                  className="bg-gray-50 border rounded-xl focus:ring-2 focus:ring-emerald-500 px-4 py-2"
                  allowDecimals={true}
                  decimalPlaces={2}
                />
              </div>
            </div>
            <div className="p-6 bg-gray-50 rounded-b-2xl flex gap-3">
              <Button 
                onClick={() => setShowAddModal(false)}
                variant="ghost"
                disabled={createAccountMutation.isPending}
              >
                Cancel
              </Button>
              <Button 
                onClick={handleAddAccount}
                variant="primary"
                size="md"
                className="flex-1"
                disabled={createAccountMutation.isPending || !newAcc.name}
              >
                {createAccountMutation.isPending ? 'Creating...' : 'Create Account'}
              </Button>
            </div>
          </div>
        </div>
      )}
      <AccountBalanceAdjustmentModal
        isOpen={!!balanceAdjustment}
        account={balanceAdjustment?.account ?? null}
        action={balanceAdjustment?.action ?? 'deposit'}
        onClose={() => setBalanceAdjustment(null)}
      />
      <TransferModal isOpen={showTransferModal} onClose={closeTransferModal} />
    </div>
  );
};

export default Banking;


