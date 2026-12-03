import React, { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Copy, KeyRound, RefreshCw, Trash2 } from 'lucide-react';
import { Button, LoadingOverlay } from '../components';
import { apiAction, apiRest } from '../src/services/apiClient';
import { useAuth } from '../src/contexts/AuthProvider';
import { useToastNotifications } from '../src/contexts/ToastContext';
import { useCapabilitySettings, useCourierSettings, useDeployments, useMaintenanceStatus, usePaymentGatewaySettings, useAgentSettings, useBusinessGrowthSettings, useEmailSettings, useVoiceSurveyIntegrationSettings, useSmsSettings } from '../src/hooks/useQueries';
import { useSetMaintenanceStatus, useUpdateCourierSettings, useUpdatePaymentGatewaySettings, useUpdateAgentSettings, useUpdateBusinessGrowthSettings, useUpdateEmailSettings, useUpdateVoiceSurveyIntegrationSettings, useConnectFraudspySteadfast, useUpdateCapabilitySettings, useUpdateSmsSettings } from '../src/hooks/useMutations';
import { hasAdminAccess, type DeploymentScope, type PaymentGatewaySettings, type AgentSettings, type BusinessGrowthSettings, type VoiceSurveyIntegrationSettings, type SmsSettings } from '../types';
import { theme } from '../theme';
import { compressImage, formatDateTime } from '../utils';
import { DEFAULT_MAINTENANCE_CONTENT } from '../src/config/maintenance';
import LlmSettingsPanel from '../components/LlmSettingsPanel';

type TabId = 'copyright' | 'payment-gateway' | 'fraud-checker' | 'maintenance' | 'llms' | 'agent' | 'business_growth' | 'email' | 'awajdigital' | 'sms-service' | 'api' | 'update';
type DeveloperUpdateSettings = { enabled: boolean; method: 'git' | 'package'; currentVersion: string };
type ManualUpdateResult = { updated: boolean; method: string; localVersion: string | null; remoteVersion: string | null; schema: string | null; updatedAt: string };
type ApiKeyScope =
  | 'orders.read' | 'customers.read' | 'transactions.read' | 'bills.read' | 'vendors.read' | 'accounts.read' | 'accounts.read_balance'
  | 'orders.create' | 'orders.update' | 'orders.delete'
  | 'customers.create' | 'customers.update' | 'customers.delete'
  | 'vendors.create' | 'vendors.update' | 'vendors.delete'
  | 'bills.create' | 'bills.update' | 'bills.delete'
  | 'products.read' | 'products.create' | 'products.update' | 'products.delete';
type ApiKeyRecord = {
  id: string;
  label: string;
  key_prefix: string;
  scopes: ApiKeyScope[];
  created_at: string;
  expires_at: string | null;
  revoked_at: string | null;
  last_used_at: string | null;
};
type ApiKeyCreateResponse = ApiKeyRecord & { api_key: string };

const API_KEY_READ_SCOPE_OPTIONS: Array<{ scope: ApiKeyScope; label: string }> = [
  { scope: 'orders.read', label: 'Orders' },
  { scope: 'customers.read', label: 'Customers' },
  { scope: 'transactions.read', label: 'Transactions' },
  { scope: 'bills.read', label: 'Bills' },
  { scope: 'vendors.read', label: 'Vendors' },
  { scope: 'accounts.read', label: 'Accounts' },
  { scope: 'products.read', label: 'Products' },
  { scope: 'accounts.read_balance', label: 'Account balances' },
];
const API_KEY_WRITE_SCOPE_OPTIONS: Array<{ scope: ApiKeyScope; label: string }> = [
  { scope: 'orders.create', label: 'Create orders' },
  { scope: 'orders.update', label: 'Update orders' },
  { scope: 'orders.delete', label: 'Delete orders' },
  { scope: 'customers.create', label: 'Create customers' },
  { scope: 'customers.update', label: 'Update customers' },
  { scope: 'customers.delete', label: 'Delete customers' },
  { scope: 'vendors.create', label: 'Create vendors' },
  { scope: 'vendors.update', label: 'Update vendors' },
  { scope: 'vendors.delete', label: 'Delete vendors' },
  { scope: 'bills.create', label: 'Create bills' },
  { scope: 'bills.update', label: 'Update bills' },
  { scope: 'bills.delete', label: 'Delete bills' },
  { scope: 'products.create', label: 'Create products' },
  { scope: 'products.update', label: 'Update products' },
  { scope: 'products.delete', label: 'Delete products' },
];
type MaintenanceContentForm = {
  imageUrl: string;
  caption: string;
  subtitle: string;
  explanation: string;
  endsAt: string;
};

const toLocalDateTimeInput = (value?: string | null): string => {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
  return local.toISOString().slice(0, 16);
};

const toIsoDateTime = (value: string): string | null => {
  if (!value.trim()) return null;
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
};

const emptyGateway: PaymentGatewaySettings = {
  piprapayBaseUrl: '',
  piprapayApiKey: '',
  piprapayMerchantId: '',
  piprapayIpnSecret: '',
  piprapayWebhookUrl: '',
  piprapayReturnUrl: '',
};

const emptyAgentSettings: AgentSettings = {
  enabled: false,
  showPlanActivity: true,
  showToolActivity: true,
  maxReasoningSteps: 8,
  maxToolCalls: 12,
  queryRowLimit: 100,
  queryTimeoutMs: 15000,
  queryMaxColumns: 30,
  queryMaxBytes: 100000,
  runTimeoutSeconds: 240,
  contextBudgetTokens: 12000,
  maxOutputTokens: 4096,
  retryLimit: 2,
  confirmationExpiryMinutes: 15,
  leaseSeconds: 90,
};

const emptyBusinessGrowthSettings: BusinessGrowthSettings = {
  recommendationCacheHours: 6,
};

const emptyVoiceSurveyIntegration: VoiceSurveyIntegrationSettings = {
  apiToken: '',
  sender: '',
  templateName: '',
  webhookSecret: '',
  webhookUrl: '',
  balance: 0,
  pulseSeconds: 60,
  takaPerPulse: 0.55,
  rechargeNotificationEnabled: true,
};
const emptySmsSettings: SmsSettings = { apiKey: '', autoEnabled: false, sendTiming: 'after_order', callStatuses: [], templates: {} };

const DeveloperSettings: React.FC = () => {
  const { user } = useAuth();
  const [searchParams, setSearchParams] = useSearchParams();
  const toast = useToastNotifications();
  const { data: capabilitySettings, isPending: loadingCapabilities } = useCapabilitySettings(Boolean(user));
  const { data: courierSettings, isPending: loadingCourierSettings } = useCourierSettings();
  const { data: gatewaySettings, isPending: loadingGateway } = usePaymentGatewaySettings(user?.role === 'Developer');
  const { data: maintenanceStatus, isPending: loadingMaintenance } = useMaintenanceStatus(Boolean(user));
  const { data: deployments, isLoading: isLoadingDeployments, isError: isDeploymentsError, error: deploymentsError } = useDeployments(user?.role === 'Developer');
  const { data: agentSettings, isPending: loadingAgent } = useAgentSettings(user?.role === 'Developer');
  const { data: businessGrowthSettings, isPending: loadingBusinessGrowth } = useBusinessGrowthSettings(user?.role === 'Developer');
  const { data: emailSettingsData, isPending: loadingEmailSettings } = useEmailSettings(user?.role === 'Developer');
  const { data: voiceSurveyIntegrationData, isPending: loadingVoiceSurveyIntegration } = useVoiceSurveyIntegrationSettings(user?.role === 'Developer');
  const { data: smsSettingsData, isPending: loadingSmsSettings } = useSmsSettings(user?.role === 'Developer');
  const updateCourierSettings = useUpdateCourierSettings();
  const updateGateway = useUpdatePaymentGatewaySettings();
  const setMaintenanceStatus = useSetMaintenanceStatus();
  const updateAgent = useUpdateAgentSettings();
  const updateBusinessGrowth = useUpdateBusinessGrowthSettings();
  const updateEmail = useUpdateEmailSettings();
  const updateVoiceSurveyIntegration = useUpdateVoiceSurveyIntegrationSettings();
  const updateSms = useUpdateSmsSettings();
  const updateCapabilitySettings = useUpdateCapabilitySettings();
  const connectFraudspySteadfast = useConnectFraudspySteadfast();

  const [maintenanceModeEnabled, setMaintenanceModeEnabled] = useState(false);
  const [maintenanceDeploymentScope, setMaintenanceDeploymentScope] = useState<DeploymentScope>('all');
  const [maintenanceTargetDeployments, setMaintenanceTargetDeployments] = useState<string[]>([]);
  const [maintenanceDeploymentSearch, setMaintenanceDeploymentSearch] = useState('');
  const maintenanceFormDirty = useRef(false);
  const [maintenanceContent, setMaintenanceContent] = useState<MaintenanceContentForm>({ ...DEFAULT_MAINTENANCE_CONTENT, endsAt: '' });
  const [maintenanceImageName, setMaintenanceImageName] = useState<string | undefined>(undefined);
  const [isCompressingMaintenanceImage, setIsCompressingMaintenanceImage] = useState(false);
  const [agentForm, setAgentForm] = useState<AgentSettings>(emptyAgentSettings);
  const [businessGrowthForm, setBusinessGrowthForm] = useState<BusinessGrowthSettings>(emptyBusinessGrowthSettings);
  const [voiceSurveyIntegrationForm, setVoiceSurveyIntegrationForm] = useState<VoiceSurveyIntegrationSettings>(emptyVoiceSurveyIntegration);
  const [smsForm, setSmsForm] = useState<SmsSettings>(emptySmsSettings);
  const [copyrightForm, setCopyrightForm] = useState('');
  const [apiKeys, setApiKeys] = useState<ApiKeyRecord[]>([]);
  const [apiKeysLoading, setApiKeysLoading] = useState(false);
  const [apiKeyLabel, setApiKeyLabel] = useState('');
  const [apiKeyExpiresAt, setApiKeyExpiresAt] = useState('');
  const [apiKeyScopes, setApiKeyScopes] = useState<ApiKeyScope[]>(['orders.read']);
  const [createdApiKey, setCreatedApiKey] = useState<string | null>(null);
  const [creatingApiKey, setCreatingApiKey] = useState(false);
  const [revokingApiKeyId, setRevokingApiKeyId] = useState<string | null>(null);
  const [developerUpdateSettings, setDeveloperUpdateSettings] = useState<DeveloperUpdateSettings | null>(null);
  const [loadingUpdateSettings, setLoadingUpdateSettings] = useState(false);
  const [savingAutoUpdate, setSavingAutoUpdate] = useState(false);
  const [runningManualUpdate, setRunningManualUpdate] = useState(false);
  const [manualUpdateResult, setManualUpdateResult] = useState<ManualUpdateResult | null>(null);

  const urlTab = searchParams.get('tab');
  const tabIds: TabId[] = ['copyright', 'llms', 'agent', 'business_growth', 'awajdigital', 'sms-service', 'api', 'update'];
  const [activeTab, setActiveTab] = useState<TabId>(tabIds.includes(urlTab as TabId) ? (urlTab as TabId) : 'copyright');
  const [gatewayForm, setGatewayForm] = useState<PaymentGatewaySettings>(emptyGateway);
  const [fraudSettings, setFraudSettings] = useState<{ provider: 'bdcourier' | 'fraudspy'; apiKey: string; fraudspyApiKey: string }>({
    provider: 'bdcourier',
    apiKey: '',
    fraudspyApiKey: '',
  });
  const [emailForm, setEmailForm] = useState({
    recipientEmail: '',
    smtpHost: '',
    smtpPort: 587,
    smtpUsername: '',
    smtpPassword: '',
    smtpEncryption: 'tls' as 'tls' | 'ssl' | 'none',
    senderEmail: '',
    senderName: '',
  });

  const filteredMaintenanceDeployments = useMemo(() => {
    if (!deployments) return [];
    const query = maintenanceDeploymentSearch.trim().toLowerCase();
    if (!query) return deployments;
    return deployments.filter((deployment) =>
      deployment.name.toLowerCase().includes(query)
      || deployment.slug.toLowerCase().includes(query)
      || (deployment.domain || '').toLowerCase().includes(query)
    );
  }, [deployments, maintenanceDeploymentSearch]);

  useEffect(() => {
    if (gatewaySettings) {
      setGatewayForm(gatewaySettings);
    }
  }, [gatewaySettings]);

  useEffect(() => {
    if (courierSettings) {
      setFraudSettings({
        provider: (courierSettings.fraudChecker?.provider as 'bdcourier' | 'fraudspy') || 'bdcourier',
        apiKey: courierSettings.fraudChecker?.apiKey || '',
        fraudspyApiKey: courierSettings.fraudChecker?.fraudspyApiKey || '',
      });
    }
  }, [courierSettings]);

  useEffect(() => {
    if (!maintenanceFormDirty.current && maintenanceStatus?.maintenanceEnabled !== undefined) {
      setMaintenanceModeEnabled(maintenanceStatus.maintenanceModeEnabled ?? maintenanceStatus.maintenanceEnabled);
      setMaintenanceDeploymentScope(maintenanceStatus.deploymentScope || 'all');
      setMaintenanceTargetDeployments(maintenanceStatus.targetDeployments || []);
      setMaintenanceContent({
        imageUrl: maintenanceStatus.imageUrl || DEFAULT_MAINTENANCE_CONTENT.imageUrl,
        caption: maintenanceStatus.caption || DEFAULT_MAINTENANCE_CONTENT.caption,
        subtitle: maintenanceStatus.subtitle || DEFAULT_MAINTENANCE_CONTENT.subtitle,
        explanation: maintenanceStatus.explanation || DEFAULT_MAINTENANCE_CONTENT.explanation,
        endsAt: toLocalDateTimeInput(maintenanceStatus.endsAt),
      });
      setMaintenanceImageName(undefined);
    }
  }, [maintenanceStatus]);

  useEffect(() => {
    if (agentSettings) {
      setAgentForm(agentSettings);
    }
  }, [agentSettings]);

  useEffect(() => {
    if (businessGrowthSettings) {
      setBusinessGrowthForm(businessGrowthSettings);
    }
  }, [businessGrowthSettings]);

  useEffect(() => {
    if (emailSettingsData) {
      setEmailForm(emailSettingsData);
    }
  }, [emailSettingsData]);

  useEffect(() => {
    if (voiceSurveyIntegrationData) {
      setVoiceSurveyIntegrationForm(voiceSurveyIntegrationData);
    }
  }, [voiceSurveyIntegrationData]);

  useEffect(() => { if (smsSettingsData) setSmsForm(smsSettingsData); }, [smsSettingsData]);

  useEffect(() => {
    if (activeTab !== 'update' || user?.role !== 'Developer') return;
    let isCurrent = true;
    setLoadingUpdateSettings(true);
    apiAction<DeveloperUpdateSettings>('getDeveloperUpdateSettings')
      .then((settings) => { if (isCurrent) setDeveloperUpdateSettings(settings); })
      .catch((error) => { if (isCurrent) toast.error(error instanceof Error ? error.message : 'Could not load update settings.'); })
      .finally(() => { if (isCurrent) setLoadingUpdateSettings(false); });
    return () => { isCurrent = false; };
  }, [activeTab, user?.role, toast]);

  useEffect(() => {
    if (activeTab !== 'api' || user?.role !== 'Developer') return;
    let isCurrent = true;
    setApiKeysLoading(true);
    apiRest<{ data: ApiKeyRecord[] }>('keys')
      .then((response) => {
        if (isCurrent) setApiKeys(response.data || []);
      })
      .catch((error) => {
        if (isCurrent) toast.error(error instanceof Error ? error.message : 'Could not load API keys.');
      })
      .finally(() => {
        if (isCurrent) setApiKeysLoading(false);
      });
    return () => { isCurrent = false; };
  }, [activeTab, user?.role, toast]);

  useEffect(() => {
    if (capabilitySettings) {
      setCopyrightForm(capabilitySettings.copyrightName || '');
    }
  }, [capabilitySettings]);

  useEffect(() => {
    const tab = searchParams.get('tab');
    if (tab && tabIds.includes(tab as TabId) && tab !== activeTab) {
      setActiveTab(tab as TabId);
    }
  }, [searchParams]);

  useEffect(() => {
    const nextParams = new URLSearchParams(searchParams);
    nextParams.set('tab', activeTab);
    setSearchParams(nextParams, { replace: true });
  }, [activeTab]);

  if (!user) {
    return <div className="p-8 text-center text-gray-500">Loading developer settings...</div>;
  }

  if (!hasAdminAccess(user.role) || user.role !== 'Developer') {
    return (
      <div className="max-w-3xl mx-auto">
        <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-8 text-center">
          <p className="text-[10px] font-black uppercase tracking-[0.2em] text-gray-400">Developer Access Only</p>
          <h2 className="mt-3 text-2xl font-black text-gray-900">Developer settings are available only to developer users.</h2>
        </div>
      </div>
    );
  }

  const saveGateway = async () => {
    const toastId = toast.loading('Saving payment settings...');
    try {
      await updateGateway.mutateAsync(gatewayForm);
      toast.update(toastId, 'Payment settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Could not save payment settings. Please try again.', 'error');
    }
  };

  const saveFraudSettings = async () => {
    const toastId = toast.loading('Saving fraud checker settings...');
    try {
      await updateCourierSettings.mutateAsync({ fraudChecker: fraudSettings });
      toast.update(toastId, 'Fraud checker settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Failed to save fraud checker settings.', 'error');
    }
  };

  const handleConnectSteadfast = async () => {
    const toastId = toast.loading('Connecting Steadfast to FraudSpy...');
    try {
      const res = await connectFraudspySteadfast.mutateAsync();
      toast.update(toastId, res.message || 'Steadfast connected successfully.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Failed to connect Steadfast.', 'error');
    }
  };

  const toggleMaintenanceDeployment = (slug: string) => {
    maintenanceFormDirty.current = true;
    setMaintenanceTargetDeployments((current) =>
      current.includes(slug)
        ? current.filter((key) => key !== slug)
        : [...current, slug]
    );
  };

  const updateMaintenanceContent = (field: keyof typeof maintenanceContent, value: string) => {
    maintenanceFormDirty.current = true;
    setMaintenanceContent((current) => ({ ...current, [field]: value }));
  };

  const handleMaintenanceImageUpload = async (event: React.ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (!file.type.startsWith('image/')) {
      toast.error('Select a valid image file.');
      return;
    }

    setIsCompressingMaintenanceImage(true);
    try {
      const compressed = await compressImage(file, { maxWidth: 1200, maxHeight: 1200, quality: 0.82, force: true });
      maintenanceFormDirty.current = true;
      setMaintenanceImageName(file.name);
      setMaintenanceContent((current) => ({ ...current, imageUrl: compressed }));
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Failed to process the image.');
    } finally {
      setIsCompressingMaintenanceImage(false);
    }
  };

  const resetMaintenanceContent = () => {
    maintenanceFormDirty.current = true;
    setMaintenanceImageName(undefined);
    setMaintenanceContent({ ...DEFAULT_MAINTENANCE_CONTENT, endsAt: '' });
  };

  const saveMaintenanceMode = async (nextEnabled: boolean, action: 'save' | 'toggle' = 'toggle') => {
    if (nextEnabled && maintenanceDeploymentScope !== 'all' && maintenanceTargetDeployments.length === 0) {
      toast.error('Select at least one deployment.');
      return;
    }

    maintenanceFormDirty.current = true;
    const toastId = toast.loading('Updating maintenance mode...');
    try {
      const result = await setMaintenanceStatus.mutateAsync({
        maintenanceEnabled: nextEnabled,
        deploymentScope: maintenanceDeploymentScope,
        targetDeployments: maintenanceDeploymentScope === 'all' ? [] : maintenanceTargetDeployments,
        imageUrl: maintenanceContent.imageUrl,
        imageName: maintenanceImageName,
        caption: maintenanceContent.caption,
        subtitle: maintenanceContent.subtitle,
        explanation: maintenanceContent.explanation,
        endsAt: toIsoDateTime(maintenanceContent.endsAt),
      });
      setMaintenanceModeEnabled(result.maintenanceModeEnabled ?? nextEnabled);
      setMaintenanceDeploymentScope(result.deploymentScope || 'all');
      setMaintenanceTargetDeployments(result.targetDeployments || []);
      setMaintenanceContent({
        imageUrl: result.imageUrl || DEFAULT_MAINTENANCE_CONTENT.imageUrl,
        caption: result.caption || DEFAULT_MAINTENANCE_CONTENT.caption,
        subtitle: result.subtitle || DEFAULT_MAINTENANCE_CONTENT.subtitle,
        explanation: result.explanation || DEFAULT_MAINTENANCE_CONTENT.explanation,
        endsAt: toLocalDateTimeInput(result.endsAt),
      });
      setMaintenanceImageName(undefined);
      maintenanceFormDirty.current = false;
      const savedEnabled = result.maintenanceModeEnabled ?? nextEnabled;
      const message = action === 'save'
        ? 'Maintenance settings saved.'
        : nextEnabled && !savedEnabled
          ? 'The selected end time has passed, so maintenance remains disabled.'
          : savedEnabled
            ? 'Maintenance settings saved and enabled.'
            : 'Maintenance mode disabled.';
      toast.update(toastId, message, 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Failed to update maintenance mode.', 'error');
    }
  };

  const saveAgentSettings = async () => {
    const toastId = toast.loading('Saving Mame AI settings...');
    try {
      await updateAgent.mutateAsync(agentForm);
      toast.update(toastId, 'Mame AI settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Failed to save Mame AI settings.', 'error');
    }
  };

  const saveBusinessGrowthSettings = async () => {
    const toastId = toast.loading('Saving business growth settings...');
    try {
      await updateBusinessGrowth.mutateAsync(businessGrowthForm);
      toast.update(toastId, 'Business growth settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Failed to save business growth settings.', 'error');
    }
  };

  const saveEmailSettings = async () => {
    const toastId = toast.loading('Saving email settings...');
    try {
      await updateEmail.mutateAsync(emailForm);
      toast.update(toastId, 'Email settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Failed to save email settings.', 'error');
    }
  };

  const saveVoiceSurveyIntegration = async () => {
    const toastId = toast.loading('Saving voice survey connection...');
    try {
      const settings = await updateVoiceSurveyIntegration.mutateAsync(voiceSurveyIntegrationForm);
      setVoiceSurveyIntegrationForm(settings);
      toast.update(toastId, 'Voice survey connection saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Could not save the voice survey connection. Please try again.', 'error');
    }
  };

  const saveSms = async () => {
    const toastId = toast.loading('Saving SMS service settings...');
    try { const settings = await updateSms.mutateAsync(smsForm); setSmsForm(settings); toast.update(toastId, 'SMS service settings saved.', 'success'); }
    catch (error) { toast.update(toastId, error instanceof Error ? error.message : 'Could not save SMS service settings.', 'error'); }
  };

  const saveAutoUpdate = async (enabled: boolean) => {
    setSavingAutoUpdate(true);
    try {
      const settings = await apiAction<{ enabled: boolean }>('setDeveloperAutoUpdate', { enabled });
      setDeveloperUpdateSettings((current) => current ? { ...current, enabled: settings.enabled } : current);
      toast.success(`Automatic updates ${settings.enabled ? 'enabled' : 'disabled'}.`);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not save the automatic update setting.');
    } finally {
      setSavingAutoUpdate(false);
    }
  };

  const runManualUpdate = async () => {
    if (!window.confirm('Run an application update now? This may briefly interrupt the app while files and the database schema are updated.')) return;
    setRunningManualUpdate(true);
    setManualUpdateResult(null);
    const toastId = toast.loading('Running application update...');
    try {
      const result = await apiAction<ManualUpdateResult>('runDeveloperUpdate');
      setManualUpdateResult(result);
      toast.update(toastId, result.updated ? `Updated to version ${result.remoteVersion || 'latest'}.` : 'The application is already up to date.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'The application update failed.', 'error');
    } finally {
      setRunningManualUpdate(false);
    }
  };

  const saveCopyrightSettings = async () => {
    const toastId = toast.loading('Saving copyright settings...');
    try {
      await updateCapabilitySettings.mutateAsync({ copyrightName: copyrightForm.trim() });
      toast.update(toastId, 'Copyright settings saved.', 'success');
    } catch (error) {
      toast.update(toastId, error instanceof Error ? error.message : 'Could not save the copyright settings. Please try again.', 'error');
    }
  };

  const toggleApiKeyScope = (scope: ApiKeyScope) => {
    setApiKeyScopes((current) => {
      if (scope === 'accounts.read_balance' && !current.includes('accounts.read')) return current;
      if (current.includes(scope)) {
        const remaining = current.filter((value) => value !== scope);
        return scope === 'accounts.read' ? remaining.filter((value) => value !== 'accounts.read_balance') : remaining;
      }
      return [...current, scope];
    });
  };

  const generateApiKey = async () => {
    const label = apiKeyLabel.trim();
    if (!label) {
      toast.error('Enter a label for this API key.');
      return;
    }
    if (apiKeyScopes.length === 0) {
      toast.error('Select at least one API scope.');
      return;
    }
    const expiresAt = toIsoDateTime(apiKeyExpiresAt);
    if (apiKeyExpiresAt && !expiresAt) {
      toast.error('Choose a valid expiration date.');
      return;
    }

    setCreatingApiKey(true);
    setCreatedApiKey(null);
    try {
      const created = await apiRest<ApiKeyCreateResponse>('keys', {
        method: 'POST',
        body: { label, scopes: apiKeyScopes, expires_at: expiresAt },
      });
      const { api_key: secret, ...metadata } = created;
      setCreatedApiKey(secret);
      setApiKeys((current) => [metadata, ...current.filter((key) => key.id !== metadata.id)]);
      setApiKeyLabel('');
      setApiKeyExpiresAt('');
      toast.success('API key created. Copy it now; it will not be shown again.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not generate an API key.');
    } finally {
      setCreatingApiKey(false);
    }
  };

  const copyApiKey = async () => {
    if (!createdApiKey) return;
    try {
      await navigator.clipboard.writeText(createdApiKey);
      toast.success('API key copied.');
    } catch {
      toast.error('Clipboard access failed. Select the key and copy it manually.');
    }
  };

  const revokeApiKey = async (key: ApiKeyRecord) => {
    if (key.revoked_at || !window.confirm(`Revoke the API key "${key.label}"?`)) return;
    setRevokingApiKeyId(key.id);
    try {
      await apiRest(`keys/${encodeURIComponent(key.id)}`, { method: 'DELETE' });
      setApiKeys((current) => current.map((item) => item.id === key.id ? { ...item, revoked_at: new Date().toISOString() } : item));
      toast.success('API key revoked.');
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Could not revoke the API key.');
    } finally {
      setRevokingApiKeyId(null);
    }
  };

  const tabs: Array<{ id: TabId; label: string }> = [
    { id: 'copyright', label: 'Copyright' },
    { id: 'llms', label: 'LLMs' },
    { id: 'agent', label: 'Mame AI' },
    { id: 'business_growth', label: 'Business Growth' },
    { id: 'awajdigital', label: 'AwajDigital' },
    { id: 'sms-service', label: 'SMS Service' },
    { id: 'api', label: 'API' },
    { id: 'update', label: 'Update' },
  ];

  return (
    <div className="max-w-6xl mx-auto space-y-6">
      <LoadingOverlay
        isLoading={loadingCapabilities || loadingCourierSettings || loadingGateway || loadingMaintenance || loadingAgent || loadingBusinessGrowth || loadingEmailSettings || loadingVoiceSurveyIntegration || loadingSmsSettings || (activeTab === 'update' && loadingUpdateSettings) || updateGateway.isPending || updateCourierSettings.isPending || updateAgent.isPending || updateBusinessGrowth.isPending || updateEmail.isPending || updateVoiceSurveyIntegration.isPending || updateSms.isPending}
        message="Loading developer settings..."
      />

      <div className="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
        <div />
        {activeTab === 'copyright' && <Button onClick={saveCopyrightSettings} variant="primary">Save Copyright</Button>}
        {activeTab === 'payment-gateway' && <Button onClick={saveGateway} variant="primary">Save Gateway</Button>}
        {activeTab === 'fraud-checker' && <Button onClick={saveFraudSettings} variant="primary">Save Fraud Checker</Button>}
        {activeTab === 'agent' && <Button onClick={saveAgentSettings} variant="primary">Save Mame AI Settings</Button>}
        {activeTab === 'business_growth' && <Button onClick={saveBusinessGrowthSettings} variant="primary">Save Business Growth Settings</Button>}
        {activeTab === 'email' && <Button onClick={saveEmailSettings} variant="primary">Save Email Settings</Button>}
        {activeTab === 'awajdigital' && <Button onClick={saveVoiceSurveyIntegration} variant="primary">Save AwajDigital</Button>}
        {activeTab === 'sms-service' && <Button onClick={saveSms} variant="primary">Save SMS Service</Button>}
      </div>

      <div className="grid gap-4 lg:grid-cols-[240px_1fr]">
        <div className="space-y-1 rounded-2xl border border-gray-100 bg-white p-4 shadow-sm">
          {tabs.map((tab) => (
            <button
              key={tab.id}
              onClick={() => setActiveTab(tab.id)}
              className={`flex w-full items-center justify-start gap-3 rounded-2xl px-4 py-3 text-left text-sm font-medium transition-all ${
                activeTab === tab.id
                  ? `${theme.colors.primary[600]} text-white shadow-sm border border-gray-100 ring-1 ring-[#ebf4ff]`
                  : 'text-gray-500 hover:bg-gray-50'
              }`}
            >
              {tab.label}
            </button>
          ))}
        </div>

        <div className="space-y-6">
          {activeTab === 'copyright' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div>
                <h3 className="text-xl font-black text-gray-900">Copyright</h3>
                <p className="mt-1 text-sm text-gray-500">Set the name that appears in the global footer as “© {new Date().getFullYear()} {copyrightForm || 'Your name'}”.</p>
              </div>

              <label className="block space-y-2">
                <span className="text-xs font-black uppercase tracking-widest text-gray-400">Copyright Name</span>
                <input
                  type="text"
                  value={copyrightForm}
                  onChange={(event) => setCopyrightForm(event.target.value)}
                  placeholder="MamePilot"
                  className="w-full rounded-xl border border-gray-200 px-4 py-3"
                />
              </label>
            </section>
          )}

          {activeTab === 'maintenance' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div>
                <h3 className="text-xl font-black text-gray-900">Maintenance Mode</h3>
                <p className="mt-1 text-sm text-gray-500">When enabled, non-developer users in the selected deployments are redirected to the maintenance page and cannot log in.</p>
              </div>

              <div className={`rounded-xl border px-4 py-3 text-sm font-bold ${maintenanceModeEnabled ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800'}`}>
                {maintenanceModeEnabled ? 'Maintenance mode is currently enabled.' : 'Maintenance mode is currently disabled.'}
              </div>

              <div className="rounded-[1.35rem] border border-gray-100 bg-gray-50/80 p-4 space-y-5">
                <div>
                  <label className="text-[10px] font-black uppercase tracking-[0.18em] text-gray-400">Maintenance Message</label>
                  <p className="mt-1 text-sm text-gray-500">Customize what visitors see while the selected deployments are offline. Empty text fields use the defaults.</p>
                </div>

                <div className="flex flex-col gap-4 sm:flex-row sm:items-center">
                  <div className="h-24 w-24 shrink-0 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                    <img
                      src={maintenanceContent.imageUrl || DEFAULT_MAINTENANCE_CONTENT.imageUrl}
                      alt="Maintenance thumbnail"
                      className="h-full w-full object-cover"
                      onError={(event) => { event.currentTarget.src = DEFAULT_MAINTENANCE_CONTENT.imageUrl; }}
                    />
                  </div>
                  <div className="space-y-2">
                    <p className="text-xs font-black uppercase tracking-widest text-gray-400">Image</p>
                    <input id="maintenance-image-upload" type="file" accept="image/*" className="hidden" onChange={handleMaintenanceImageUpload} />
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      loading={isCompressingMaintenanceImage}
                      onClick={() => document.getElementById('maintenance-image-upload')?.click()}
                    >
                      {maintenanceContent.imageUrl === DEFAULT_MAINTENANCE_CONTENT.imageUrl ? 'Upload Image' : 'Change Image'}
                    </Button>
                  </div>
                </div>

                <label className="block space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Caption</span>
                  <input
                    type="text"
                    value={maintenanceContent.caption}
                    onChange={(event) => updateMaintenanceContent('caption', event.target.value)}
                    placeholder={DEFAULT_MAINTENANCE_CONTENT.caption}
                    className="w-full rounded-xl border border-gray-200 bg-white px-4 py-3"
                  />
                </label>

                <label className="block space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Subtitle</span>
                  <textarea
                    rows={2}
                    value={maintenanceContent.subtitle}
                    onChange={(event) => updateMaintenanceContent('subtitle', event.target.value)}
                    placeholder={DEFAULT_MAINTENANCE_CONTENT.subtitle}
                    className="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3"
                  />
                </label>

                <label className="block space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Explanation</span>
                  <textarea
                    rows={4}
                    value={maintenanceContent.explanation}
                    onChange={(event) => updateMaintenanceContent('explanation', event.target.value)}
                    placeholder={DEFAULT_MAINTENANCE_CONTENT.explanation}
                    className="w-full resize-y rounded-xl border border-gray-200 bg-white px-4 py-3"
                  />
                </label>

                <label className="block max-w-md space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Maintenance Ends At</span>
                  <input
                    type="datetime-local"
                    value={maintenanceContent.endsAt}
                    onChange={(event) => updateMaintenanceContent('endsAt', event.target.value)}
                    className="w-full rounded-xl border border-gray-200 bg-white px-4 py-3"
                  />
                  <p className="text-xs text-gray-400">The visitor sees a countdown in their own local time. Leave this empty for no automatic expiry.</p>
                </label>

                <Button type="button" variant="outline" size="sm" onClick={resetMaintenanceContent}>
                  Reset Message Defaults
                </Button>
              </div>

              <div className="rounded-[1.35rem] border border-gray-100 bg-gray-50/80 p-4 space-y-3">
                <label className="text-[10px] font-black uppercase tracking-[0.18em] text-gray-400">Target Deployments</label>
                <p className="text-sm text-gray-500">Choose which deployments enter maintenance mode.</p>
                <div className="flex flex-wrap gap-2">
                  {(['all', 'include', 'exclude'] as DeploymentScope[]).map((scope) => {
                    const selected = maintenanceDeploymentScope === scope;
                    const label = scope === 'all' ? 'All deployments' : scope === 'include' ? 'Specific deployments' : 'All except specific';
                    return (
                      <button
                        key={scope}
                        type="button"
                        onClick={() => {
                          maintenanceFormDirty.current = true;
                          setMaintenanceDeploymentScope(scope);
                          if (scope === 'all') setMaintenanceTargetDeployments([]);
                        }}
                        className={`rounded-full px-4 py-2 text-xs font-black uppercase tracking-[0.18em] transition-all ${
                          selected
                            ? 'bg-[var(--primary-color,#0f2f57)] text-white'
                            : 'border border-gray-200 bg-white text-gray-500 hover:border-[var(--primary-medium,#3c5a82)] hover:bg-[var(--primary-soft,#ebf4ff)] hover:text-[var(--primary-color,#0f2f57)]'
                        }`}
                      >
                        {label}
                      </button>
                    );
                  })}
                </div>

                {maintenanceDeploymentScope !== 'all' && (
                  <div className="space-y-3 pt-1">
                    <input
                      type="text"
                      value={maintenanceDeploymentSearch}
                      onChange={(event) => setMaintenanceDeploymentSearch(event.target.value)}
                      placeholder="Search deployments..."
                      className="w-full rounded-xl border border-gray-100 bg-white px-4 py-2.5 text-sm font-medium outline-none transition-all focus:ring-2 focus:ring-[#3c5a82]"
                    />
                    {isLoadingDeployments ? (
                      <p className="py-3 text-center text-sm font-medium text-gray-400">Loading deployments...</p>
                    ) : isDeploymentsError ? (
                      <p className="py-3 text-center text-sm font-medium text-red-500">{deploymentsError?.message || 'Failed to load deployments. Check central server configuration.'}</p>
                    ) : filteredMaintenanceDeployments.length === 0 ? (
                      <p className="py-3 text-center text-sm font-medium text-gray-400">No deployments found.</p>
                    ) : (
                      <div className="max-h-60 space-y-2 overflow-y-auto pr-1">
                        {filteredMaintenanceDeployments.map((deployment) => {
                          const selected = maintenanceTargetDeployments.includes(deployment.slug);
                          return (
                            <button
                              key={deployment.slug}
                              type="button"
                              onClick={() => toggleMaintenanceDeployment(deployment.slug)}
                              className={`w-full rounded-xl px-4 py-3 text-left transition-all ${
                                selected
                                  ? 'border-2 border-[var(--primary-color,#0f2f57)] bg-[var(--primary-soft,#ebf4ff)]'
                                  : 'border border-gray-200 bg-white hover:border-[var(--primary-medium,#3c5a82)] hover:bg-[var(--primary-soft,#ebf4ff)]'
                              }`}
                            >
                              <div className="flex items-center justify-between gap-3">
                                <div className="min-w-0">
                                  <p className="truncate text-sm font-bold text-gray-900">{deployment.name}</p>
                                  <p className="mt-0.5 truncate text-[10px] font-medium tracking-wide text-gray-400">{deployment.domain || deployment.slug}</p>
                                </div>
                                <span className={`flex h-5 w-5 flex-shrink-0 items-center justify-center rounded-full border-2 ${selected ? 'border-[var(--primary-color,#0f2f57)] bg-[var(--primary-color,#0f2f57)]' : 'border-gray-300 bg-white'}`}>
                                  {selected && (
                                    <svg className="h-3 w-3 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={3}>
                                      <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                                    </svg>
                                  )}
                                </span>
                              </div>
                            </button>
                          );
                        })}
                      </div>
                    )}
                  </div>
                )}
              </div>

              <div className="flex flex-wrap gap-3">
                <Button onClick={() => saveMaintenanceMode(maintenanceModeEnabled, 'save')} variant="primary" loading={setMaintenanceStatus.isPending} disabled={isCompressingMaintenanceImage || setMaintenanceStatus.isPending}>
                  Save Maintenance Settings
                </Button>
                {maintenanceModeEnabled ? (
                  <Button onClick={() => saveMaintenanceMode(false)} variant="danger" disabled={isCompressingMaintenanceImage || setMaintenanceStatus.isPending}>
                    Disable Maintenance
                  </Button>
                ) : (
                  <Button onClick={() => saveMaintenanceMode(true)} variant="secondary" disabled={isCompressingMaintenanceImage || setMaintenanceStatus.isPending}>
                    Enable Maintenance
                  </Button>
                )}
              </div>
            </section>
          )}

          {activeTab === 'payment-gateway' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div>
                <h3 className="text-xl font-black text-gray-900">PipraPay Gateway</h3>
                <p className="mt-1 text-sm text-gray-500">Stored locally and visible only to developer users. DB admins can still read these values.</p>
              </div>
              <div className="grid gap-5 md:grid-cols-2">
                {[
                  ['piprapayBaseUrl', 'PipraPay Base URL', 'https://checkout.my-domain.com'],
                  ['piprapayApiKey', 'PipraPay API Key', ''],
                ].map(([field, label, placeholder]) => (
                  <label key={field} className="space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">{label}</span>
                    <input
                      type="text"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3"
                      value={String(gatewayForm[field as keyof PaymentGatewaySettings] || '')}
                      onChange={(e) => setGatewayForm({ ...gatewayForm, [field]: e.target.value })}
                      placeholder={placeholder}
                    />
                  </label>
                ))}
                <label className="space-y-2 md:col-span-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">PipraPay Webhook URL</span>
                  <input
                    type="text"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={String(gatewayForm.piprapayWebhookUrl || '')}
                    onChange={(e) => setGatewayForm({ ...gatewayForm, piprapayWebhookUrl: e.target.value })}
                    placeholder="https://your-deployment.com/api/?action=handlePipraPayIpn"
                  />
                  <p className="text-sm text-gray-500">Use your deployment base URL plus <span className="font-semibold text-gray-700">/api/?action=handlePipraPayIpn</span>.</p>
                </label>
                <label className="space-y-2 md:col-span-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">PipraPay Return URL</span>
                  <input
                    type="text"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={String(gatewayForm.piprapayReturnUrl || '')}
                    onChange={(e) => setGatewayForm({ ...gatewayForm, piprapayReturnUrl: e.target.value })}
                    placeholder="https://your-deployment.com/subscriptions"
                  />
                  <p className="text-sm text-gray-500">Use your deployment base URL plus <span className="font-semibold text-gray-700">/#/subscriptions</span>. This is where users return after payment.</p>
                </label>
              </div>
            </section>
          )}

          {activeTab === 'fraud-checker' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div>
                <h3 className="text-xl font-black text-gray-900">Fraud Checker</h3>
                <p className="mt-1 text-sm text-gray-500">Configure your preferred fraud checker provider and API credentials.</p>
              </div>

              {/* Provider Selection */}
              <div className="space-y-3">
                <span className="text-xs font-black uppercase tracking-widest text-gray-400">Select Fraud Checker Provider</span>
                <div className="grid gap-3 md:grid-cols-2">
                  <label
                    className={`flex items-center gap-3 p-4 rounded-xl border cursor-pointer transition-all ${
                      fraudSettings.provider === 'bdcourier'
                        ? 'border-[var(--primary-color,#0f2f57)] bg-blue-50/40 ring-1 ring-[var(--primary-color,#0f2f57)]'
                        : 'border-gray-200 hover:border-gray-300'
                    }`}
                  >
                    <input
                      type="radio"
                      name="fraud_provider"
                      value="bdcourier"
                      checked={fraudSettings.provider === 'bdcourier'}
                      onChange={() => setFraudSettings((prev) => ({ ...prev, provider: 'bdcourier' }))}
                      className="h-4 w-4 text-[var(--primary-color,#0f2f57)] focus:ring-[var(--primary-color,#0f2f57)]"
                    />
                    <div>
                      <div className="font-bold text-gray-900 text-sm">BDCourier</div>
                      <div className="text-xs text-gray-500">api.bdcourier.com</div>
                    </div>
                  </label>

                  <label
                    className={`flex items-center gap-3 p-4 rounded-xl border cursor-pointer transition-all ${
                      fraudSettings.provider === 'fraudspy'
                        ? 'border-[var(--primary-color,#0f2f57)] bg-blue-50/40 ring-1 ring-[var(--primary-color,#0f2f57)]'
                        : 'border-gray-200 hover:border-gray-300'
                    }`}
                  >
                    <input
                      type="radio"
                      name="fraud_provider"
                      value="fraudspy"
                      checked={fraudSettings.provider === 'fraudspy'}
                      onChange={() => setFraudSettings((prev) => ({ ...prev, provider: 'fraudspy' }))}
                      className="h-4 w-4 text-[var(--primary-color,#0f2f57)] focus:ring-[var(--primary-color,#0f2f57)]"
                    />
                    <div>
                      <div className="font-bold text-gray-900 text-sm">FraudSpy</div>
                      <div className="text-xs text-gray-500">fraudspy.com.bd</div>
                    </div>
                  </label>
                </div>
              </div>

              {/* API Key Inputs */}
              <div className="grid gap-5 md:grid-cols-2">
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">BDCourier API Key</span>
                  <input
                    type="text"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={fraudSettings.apiKey}
                    onChange={(e) => setFraudSettings((prev) => ({ ...prev, apiKey: e.target.value }))}
                    placeholder="Paste BDCourier API key"
                  />
                </label>

                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">FraudSpy API Key</span>
                  <input
                    type="text"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={fraudSettings.fraudspyApiKey}
                    onChange={(e) => setFraudSettings((prev) => ({ ...prev, fraudspyApiKey: e.target.value }))}
                    placeholder="Paste FraudSpy API key"
                  />
                </label>
              </div>

              <div className="flex justify-end pt-2">
                <Button onClick={saveFraudSettings} loading={updateCourierSettings.isPending}>
                  Save Fraud Settings
                </Button>
              </div>

              {/* Connect Steadfast Section */}
              <div className="pt-6 border-t border-gray-100 space-y-4">
                <div>
                  <h4 className="text-base font-bold text-gray-900">Connect Steadfast with FraudSpy</h4>
                  <p className="text-xs text-gray-500 mt-0.5">
                    Synchronize your Steadfast courier account data directly with FraudSpy.
                  </p>
                </div>

                {Boolean(courierSettings?.steadfast?.apiKey && courierSettings?.steadfast?.secretKey) ? (
                  <div className="flex items-center justify-between p-4 rounded-xl bg-gray-50 border border-gray-200">
                    <div>
                      <p className="text-sm font-semibold text-gray-800">Steadfast Credentials Available</p>
                      <p className="text-xs text-gray-500">API Key and Secret Key are configured in Courier Settings.</p>
                    </div>
                    <Button
                      variant="secondary"
                      onClick={handleConnectSteadfast}
                      loading={connectFraudspySteadfast.isPending}
                    >
                      Connect Steadfast
                    </Button>
                  </div>
                ) : (
                  <div className="p-4 rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-xs">
                    To connect Steadfast with FraudSpy, please configure your Steadfast API Key and Secret Key in Courier Settings first.
                  </div>
                )}
              </div>
            </section>
          )}

          {activeTab === 'llms' && <LlmSettingsPanel />}

          {activeTab === 'agent' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div>
                <h3 className="text-xl font-black text-gray-900">Mame AI Settings</h3>
                <p className="mt-1 text-sm text-gray-500">Control the durable Mame AI queue, safe business tools, confirmation expiry, and runtime budgets. Assign fast, reasoning, and multimodal roles in the LLMs tab.</p>
              </div>

              <div className={`rounded-2xl border p-5 ${agentForm.workerReady ? 'border-emerald-200 bg-emerald-50' : 'border-amber-200 bg-amber-50'}`}>
                <div className="flex flex-wrap items-center justify-between gap-3">
                  <div><p className="text-sm font-black text-gray-900">Worker {agentForm.workerReady ? 'ready' : 'heartbeat not detected'}</p><p className="mt-1 text-sm text-gray-600">Queue depth: {agentForm.queueDepth ?? 0} · Last heartbeat: {agentForm.workerLastHeartbeat || 'Never'}</p></div>
                  <span className={`rounded-full px-3 py-1 text-xs font-black ${agentForm.workerReady ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800'}`}>{agentForm.workerReady ? 'Ready' : 'Check cron'}</span>
                </div>
                {agentForm.workerLastSuccessAt && <p className="mt-2 text-xs font-semibold text-gray-500">Last success: {agentForm.workerLastSuccessAt}</p>}
                {agentForm.workerLastError && <p className="mt-2 text-sm font-semibold text-red-700">Last error: {agentForm.workerLastError}</p>}
              </div>

              <div className="grid gap-5 md:grid-cols-2">
                <label className="flex items-center gap-3 rounded-2xl border border-gray-100 bg-gray-50 px-5 py-4 md:col-span-2">
                  <input
                    type="checkbox"
                    checked={agentForm.enabled}
                    onChange={(e) => setAgentForm({ ...agentForm, enabled: e.target.checked })}
                    className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                  />
                  <div>
                    <p className="text-sm font-black text-gray-900">Enable Mame AI</p>
                    <p className="text-sm text-gray-500">Turn Mame AI on or off for this installation.</p>
                  </div>
                </label>
              </div>

              <div className="rounded-2xl border border-gray-100 bg-gray-50 p-5 space-y-4 md:grid md:grid-cols-2 md:gap-4">
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Max Reasoning Steps</span>
                  <input
                    type="number"
                    min={1}
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={agentForm.maxReasoningSteps}
                    onChange={(e) => setAgentForm({ ...agentForm, maxReasoningSteps: Number(e.target.value) })}
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Max Tool Calls</span>
                  <input
                    type="number"
                    min={1}
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={agentForm.maxToolCalls}
                    onChange={(e) => setAgentForm({ ...agentForm, maxToolCalls: Number(e.target.value) })}
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Query Row Limit</span>
                  <input
                    type="number"
                    min={1}
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={agentForm.queryRowLimit}
                    onChange={(e) => setAgentForm({ ...agentForm, queryRowLimit: Number(e.target.value) })}
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Query Timeout (sec)</span>
                  <input
                    type="number"
                    min={5}
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={Math.round(agentForm.queryTimeoutMs / 1000)}
                    onChange={(e) => setAgentForm({ ...agentForm, queryTimeoutMs: Number(e.target.value) * 1000 })}
                  />
                </label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Run Timeout (sec)</span><input type="number" min={30} max={900} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.runTimeoutSeconds} onChange={(e) => setAgentForm({ ...agentForm, runTimeoutSeconds: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Context Budget (tokens)</span><input type="number" min={1000} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.contextBudgetTokens} onChange={(e) => setAgentForm({ ...agentForm, contextBudgetTokens: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Output Limit (tokens)</span><input type="number" min={64} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.maxOutputTokens} onChange={(e) => setAgentForm({ ...agentForm, maxOutputTokens: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Transient Retry Limit</span><input type="number" min={0} max={5} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.retryLimit} onChange={(e) => setAgentForm({ ...agentForm, retryLimit: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Confirmation Expiry (min)</span><input type="number" min={1} max={120} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.confirmationExpiryMinutes} onChange={(e) => setAgentForm({ ...agentForm, confirmationExpiryMinutes: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Worker Lease (sec)</span><input type="number" min={30} max={300} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.leaseSeconds} onChange={(e) => setAgentForm({ ...agentForm, leaseSeconds: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Max Query Columns</span><input type="number" min={1} max={100} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.queryMaxColumns} onChange={(e) => setAgentForm({ ...agentForm, queryMaxColumns: Number(e.target.value) })} /></label>
                <label className="space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">Max Query Bytes</span><input type="number" min={10000} max={1000000} className="w-full rounded-xl border border-gray-200 px-4 py-3" value={agentForm.queryMaxBytes} onChange={(e) => setAgentForm({ ...agentForm, queryMaxBytes: Number(e.target.value) })} /></label>
              </div>

              <div className="grid gap-4 md:grid-cols-2">
                <label className="flex items-center gap-3 rounded-2xl border border-gray-100 bg-gray-50 px-5 py-4">
                  <input
                    type="checkbox"
                    checked={agentForm.showPlanActivity}
                    onChange={(e) => setAgentForm({ ...agentForm, showPlanActivity: e.target.checked })}
                    className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                  />
                  <div>
                    <p className="text-sm font-black text-gray-900">Show plan/activity summaries</p>
                    <p className="text-sm text-gray-500">Display truthful public runtime activity without exposing private model reasoning.</p>
                  </div>
                </label>
                <label className="flex items-center gap-3 rounded-2xl border border-gray-100 bg-gray-50 px-5 py-4">
                  <input
                    type="checkbox"
                    checked={agentForm.showToolActivity}
                    onChange={(e) => setAgentForm({ ...agentForm, showToolActivity: e.target.checked })}
                    className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                  />
                  <div>
                    <p className="text-sm font-black text-gray-900">Show tool activity</p>
                    <p className="text-sm text-gray-500">Show sanitized tool labels and completion status, never raw credentials or unrestricted results.</p>
                  </div>
                </label>
              </div>
            </section>
          )}

          {activeTab === 'business_growth' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div>
                <h3 className="text-xl font-black text-gray-900">Business Growth AI Settings</h3>
                <p className="mt-1 text-sm text-gray-500">Control how long recommendations are cached. Select the provider and model for Grow Your Business in the LLMs tab.</p>
              </div>

              <div className="rounded-2xl border border-blue-100 bg-blue-50 px-5 py-4 text-sm font-semibold text-blue-800">
                Credentials are managed once in Developer Settings &gt; LLMs, where Grow Your Business has its own model assignment.
              </div>

              <div className="rounded-2xl border border-gray-100 bg-gray-50 p-5 space-y-4">
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Recommendation Cache Duration (hours)</span>
                  <input
                    type="number"
                    min={1}
                    max={72}
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={businessGrowthForm.recommendationCacheHours}
                    onChange={(e) => setBusinessGrowthForm({ ...businessGrowthForm, recommendationCacheHours: Number(e.target.value) })}
                  />
                  <p className="text-sm text-gray-500">How long to cache AI-generated recommendations before regenerating. Default: 6 hours.</p>
                </label>
              </div>
            </section>
          )}

          {activeTab === 'awajdigital' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-7">
              <div>
                <h3 className="text-xl font-black text-gray-900">AwajDigital API & Webhook</h3>
                <p className="mt-1 text-sm text-gray-500">Developer-only credentials used to create survey calls and authenticate incoming result webhooks.</p>
              </div>

              <div className="grid gap-5 md:grid-cols-2">
                <label className="space-y-2 md:col-span-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">API Token (Bearer)</span>
                  <input
                    type="text"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={voiceSurveyIntegrationForm.apiToken}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, apiToken: event.target.value })}
                    placeholder="Enter the AwajDigital API token"
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Sender / Caller ID</span>
                  <input
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={voiceSurveyIntegrationForm.sender}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, sender: event.target.value })}
                    placeholder="01XXXXXXXXX"
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Template Name</span>
                  <input
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={voiceSurveyIntegrationForm.templateName}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, templateName: event.target.value })}
                    placeholder="Published survey template name"
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Stored Balance (৳)</span>
                  <input
                    type="number"
                    min="0"
                    step="0.01"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={voiceSurveyIntegrationForm.balance}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, balance: Number(event.target.value) || 0 })}
                    placeholder="Opening balance or manual correction"
                  />
                  <p className="text-xs text-gray-500">Used locally for the dashboard wallet. Successful in-app recharges add automatically.</p>
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Pulse (seconds)</span>
                  <input
                    type="number"
                    min="1"
                    step="1"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={voiceSurveyIntegrationForm.pulseSeconds}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, pulseSeconds: Math.max(1, Number(event.target.value) || 1) })}
                  />
                </label>
                <label className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-gray-400">Taka per pulse (৳)</span>
                  <input
                    type="number"
                    min="0"
                    step="0.01"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3"
                    value={voiceSurveyIntegrationForm.takaPerPulse}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, takaPerPulse: Math.max(0, Number(event.target.value) || 0) })}
                  />
                </label>
                <label className="flex items-center gap-3 rounded-xl border border-gray-200 px-4 py-3 md:col-span-2">
                  <input
                    type="checkbox"
                    checked={voiceSurveyIntegrationForm.rechargeNotificationEnabled}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, rechargeNotificationEnabled: event.target.checked })}
                  />
                  <span className="text-sm font-semibold text-gray-700">Notify all deployments and Developer users after a successful recharge</span>
                </label>
              </div>

              <div className="space-y-4 rounded-2xl border border-blue-100 bg-blue-50 p-5">
                <div>
                  <h4 className="font-black text-blue-950">Webhook Configuration</h4>
                  <p className="mt-1 text-sm text-blue-700">AwajDigital posts completed survey results to this endpoint. No result polling is required.</p>
                </div>
                <label className="block space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-blue-700">Webhook Secret</span>
                  <div className="flex flex-col gap-2 sm:flex-row">
                    <input
                      type="text"
                      className="min-w-0 flex-1 rounded-xl border border-blue-200 bg-white px-4 py-3"
                      value={voiceSurveyIntegrationForm.webhookSecret}
                      onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, webhookSecret: event.target.value, webhookUrl: '' })}
                      placeholder="Shared secret for webhook authentication"
                    />
                    <Button
                      type="button"
                      variant="outline"
                      onClick={() => {
                        const webhookSecret = Array.from(crypto.getRandomValues(new Uint8Array(32)))
                          .map((byte) => byte.toString(16).padStart(2, '0'))
                          .join('');
                        setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, webhookSecret, webhookUrl: '' });
                      }}
                    >
                      Generate
                    </Button>
                  </div>
                </label>
                <div className="space-y-2">
                  <span className="text-xs font-black uppercase tracking-widest text-blue-700">Public Webhook URL</span>
                  <input
                    type="url"
                    className="w-full rounded-xl border border-blue-200 bg-white px-4 py-3 text-sm text-blue-950"
                    value={voiceSurveyIntegrationForm.webhookUrl}
                    onChange={(event) => setVoiceSurveyIntegrationForm({ ...voiceSurveyIntegrationForm, webhookUrl: event.target.value })}
                    placeholder={`${window.location.origin}/api/webhook-survey.php?token=${voiceSurveyIntegrationForm.webhookSecret || '{webhook-secret}'}`}
                  />
                  <p className="text-xs text-blue-700">This exact URL is sent as <code>webhook_url</code> in every create-survey request. It is not configured in the AwajDigital dashboard.</p>
                </div>
              </div>
              <div className="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                <h4 className="font-black text-amber-950">cPanel cron setup required</h4>
                <p className="mt-1 text-sm text-amber-800">The automatic calling worker still requires a cPanel Cron Job on each deployment. Set it to run every minute and execute the packaged <code>backend/bin/process_survey_queue.php</code> with the deployment PHP binary. This is developer setup guidance only; the general Voice Survey tab and Auto Calling page intentionally show only an attention notice when it is not running.</p>
              </div>
            </section>
          )}

          {activeTab === 'sms-service' && (
            <section className="rounded-2xl border border-gray-100 bg-white p-8 shadow-sm space-y-6">
              <div><h3 className="text-xl font-black text-gray-900">SMS Service</h3><p className="mt-1 text-sm text-gray-500">Configure the sms.bd API used by the SMS page and automatic SMS confirmation.</p></div>
              <label className="block space-y-2"><span className="text-xs font-black uppercase tracking-widest text-gray-400">sms.bd API key</span><input type="text" className="w-full rounded-xl border border-gray-200 px-4 py-3" value={smsForm.apiKey} onChange={(event) => setSmsForm({ ...smsForm, apiKey: event.target.value })} placeholder="Enter your API key from sms.bd" /></label>
              <p className="text-sm text-gray-500">Balance is read from https://api.sms.net.bd and credentials are stored only on this deployment.</p>
            </section>
          )}

          {activeTab === 'update' && (
            <section className="space-y-6 rounded-2xl border border-gray-100 bg-white p-6 shadow-sm md:p-8">
              <div>
                <h3 className="text-xl font-black text-gray-900">Application updates</h3>
                <p className="mt-1 text-sm text-gray-500">Automatic updates change UPDATE_ENABLED in this deployment's environment file.</p>
              </div>

              <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-gray-200 p-4">
                <input
                  type="checkbox"
                  checked={developerUpdateSettings?.enabled ?? false}
                  disabled={!developerUpdateSettings || savingAutoUpdate || runningManualUpdate}
                  onChange={(event) => void saveAutoUpdate(event.target.checked)}
                  className="mt-1 h-4 w-4 accent-[#0f2f57]"
                />
                <span>
                  <span className="block font-bold text-gray-900">Enable automatic updates</span>
                  <span className="mt-1 block text-sm text-gray-500">{developerUpdateSettings?.method === 'git' ? 'Updates use the configured Git deployment.' : 'Updates use the configured release package.'} Current version: {developerUpdateSettings?.currentVersion || 'Loading...'}</span>
                </span>
              </label>

              <div className="flex flex-wrap items-center gap-3">
                <Button
                  type="button"
                  variant="primary"
                  icon={<RefreshCw className="h-4 w-4" />}
                  loading={runningManualUpdate}
                  disabled={!developerUpdateSettings || savingAutoUpdate || runningManualUpdate}
                  onClick={() => void runManualUpdate()}
                >
                  Update now
                </Button>
                {developerUpdateSettings && <span className="text-sm text-gray-500">Manual updates are available while automatic updates are disabled.</span>}
              </div>

              {manualUpdateResult && (
                <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950" role="status" aria-live="polite">
                  <p className="font-bold">Update completed using {manualUpdateResult.method}.</p>
                  <p className="mt-1">Version {manualUpdateResult.localVersion || 'unknown'} to {manualUpdateResult.remoteVersion || 'latest'}{manualUpdateResult.schema ? `; ${manualUpdateResult.schema}` : ''}</p>
                </div>
              )}
            </section>
          )}

          {activeTab === 'api' && (
            <div className="space-y-6">
              <section className="space-y-6 rounded-2xl border border-gray-100 bg-white p-6 shadow-sm md:p-8">
                <div>
                  <h3 className="text-xl font-black text-gray-900">API access</h3>
                  <p className="mt-1 text-sm text-gray-500">Grant only the read and write access this integration needs.</p>
                </div>

                <div className="grid gap-4 md:grid-cols-2">
                  <label className="block space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">Key label</span>
                    <input
                      type="text"
                      maxLength={100}
                      autoComplete="off"
                      value={apiKeyLabel}
                      onChange={(event) => setApiKeyLabel(event.target.value)}
                      placeholder="Customer automation"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                  <label className="block space-y-2">
                    <span className="text-xs font-black uppercase tracking-widest text-gray-400">Expires at (optional)</span>
                    <input
                      type="datetime-local"
                      value={apiKeyExpiresAt}
                      onChange={(event) => setApiKeyExpiresAt(event.target.value)}
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                </div>

                <fieldset className="space-y-3">
                  <legend className="text-xs font-black uppercase tracking-widest text-gray-400">Read scopes</legend>
                  <div className="grid gap-2 sm:grid-cols-2">
                    {API_KEY_READ_SCOPE_OPTIONS.map(({ scope, label }) => {
                      const selected = apiKeyScopes.includes(scope);
                      const balanceNeedsAccountRead = scope === 'accounts.read_balance' && !apiKeyScopes.includes('accounts.read');
                      return (
                        <label
                          key={scope}
                          className={`flex min-h-12 items-center gap-3 rounded-lg border px-3 py-2 text-sm ${
                            balanceNeedsAccountRead ? 'cursor-not-allowed border-gray-100 bg-gray-50 text-gray-400' : 'cursor-pointer border-gray-200 text-gray-700 hover:bg-gray-50'
                          }`}
                        >
                          <input
                            type="checkbox"
                            checked={selected}
                            disabled={balanceNeedsAccountRead}
                            onChange={() => toggleApiKeyScope(scope)}
                            className="h-4 w-4 accent-[#0f2f57]"
                          />
                          <span className="min-w-0">
                            <span className="block font-semibold">{label}</span>
                            <span className="block break-all text-xs text-gray-400">{scope}</span>
                          </span>
                        </label>
                      );
                    })}
                  </div>
                </fieldset>

                <fieldset className="space-y-3">
                  <legend className="text-xs font-black uppercase tracking-widest text-gray-400">Write scopes</legend>
                  <div className="grid gap-2 sm:grid-cols-2">
                    {API_KEY_WRITE_SCOPE_OPTIONS.map(({ scope, label }) => (
                      <label key={scope} className="flex min-h-12 cursor-pointer items-center gap-3 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 hover:bg-gray-50">
                        <input
                          type="checkbox"
                          checked={apiKeyScopes.includes(scope)}
                          onChange={() => toggleApiKeyScope(scope)}
                          className="h-4 w-4 accent-[#0f2f57]"
                        />
                        <span className="min-w-0">
                          <span className="block font-semibold">{label}</span>
                          <span className="block break-all text-xs text-gray-400">{scope}</span>
                        </span>
                      </label>
                    ))}
                  </div>
                  <p className="text-xs text-amber-700">Delete scopes soft-delete records. Order and bill changes can affect stock, payments, and related transactions.</p>
                </fieldset>

                <Button
                  type="button"
                  variant="primary"
                  icon={<KeyRound className="h-4 w-4" />}
                  loading={creatingApiKey}
                  disabled={!apiKeyLabel.trim() || apiKeyScopes.length === 0}
                  onClick={generateApiKey}
                >
                  Generate API key
                </Button>
              </section>

              {createdApiKey && (
                <section className="space-y-4 rounded-2xl border border-emerald-200 bg-emerald-50 p-6" role="status" aria-live="polite">
                  <div>
                    <h3 className="font-black text-emerald-950">New API key</h3>
                    <p className="mt-1 text-sm text-emerald-800">Copy this key now. It will not be shown again after you leave this page.</p>
                  </div>
                  <div className="flex flex-col gap-3 sm:flex-row">
                    <input
                      type="text"
                      readOnly
                      value={createdApiKey}
                      aria-label="New API key secret"
                      className="min-w-0 flex-1 rounded-lg border border-emerald-200 bg-white px-3 py-2 font-mono text-sm text-gray-900"
                    />
                    <Button type="button" variant="outline" icon={<Copy className="h-4 w-4" />} onClick={copyApiKey}>
                      Copy key
                    </Button>
                    <Button type="button" variant="ghost" onClick={() => setCreatedApiKey(null)}>
                      Hide key
                    </Button>
                  </div>
                </section>
              )}

              <section className="space-y-4 rounded-2xl border border-gray-100 bg-white p-6 shadow-sm md:p-8">
                <div className="flex flex-wrap items-end justify-between gap-3">
                  <div>
                    <h3 className="text-lg font-black text-gray-900">Integration keys</h3>
                    <p className="mt-1 text-sm text-gray-500">Secrets are never displayed in this list.</p>
                  </div>
                  {apiKeysLoading && <span className="text-sm text-gray-400">Loading keys...</span>}
                </div>

                {!apiKeysLoading && apiKeys.length === 0 ? (
                  <p className="rounded-lg border border-dashed border-gray-200 px-4 py-8 text-center text-sm text-gray-500">No API keys have been created.</p>
                ) : (
                  <div className="divide-y divide-gray-100">
                    {apiKeys.map((key) => (
                      <div key={key.id} className="flex flex-col gap-4 py-4 first:pt-0 last:pb-0 md:flex-row md:items-center md:justify-between">
                        <div className="min-w-0 space-y-2">
                          <div className="flex flex-wrap items-center gap-2">
                            <h4 className="font-bold text-gray-900">{key.label}</h4>
                            {key.revoked_at && <span className="rounded-full bg-gray-100 px-2 py-1 text-xs font-semibold text-gray-500">Revoked</span>}
                            {!key.revoked_at && key.expires_at && new Date(key.expires_at).getTime() <= Date.now() && <span className="rounded-full bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-700">Expired</span>}
                          </div>
                          <p className="break-all font-mono text-xs text-gray-500">{key.key_prefix}</p>
                          <div className="flex flex-wrap gap-1.5">
                            {key.scopes.map((scope) => (
                              <span key={scope} className="rounded bg-gray-100 px-2 py-1 text-[11px] font-medium text-gray-600">{scope}</span>
                            ))}
                          </div>
                          <p className="text-xs text-gray-400">
                            Created {formatDateTime(key.created_at)} · Expires {key.expires_at ? formatDateTime(key.expires_at) : 'never'} · Last used {key.last_used_at ? formatDateTime(key.last_used_at) : 'never'}
                          </p>
                        </div>
                        {!key.revoked_at && (
                          <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            icon={<Trash2 className="h-4 w-4" />}
                            loading={revokingApiKeyId === key.id}
                            disabled={revokingApiKeyId !== null && revokingApiKeyId !== key.id}
                            onClick={() => revokeApiKey(key)}
                          >
                            Revoke
                          </Button>
                        )}
                      </div>
                    ))}
                  </div>
                )}
              </section>
            </div>
          )}

          {activeTab === 'email' && (
            <div className="space-y-8 animate-in fade-in duration-300">
              {/* Recipient */}
              <section className="space-y-4">
                <h3 className="text-xl font-black text-gray-900">Recipient</h3>
                <p className="text-sm text-gray-500">Email address that will receive notification emails (subscription renewals, recharge confirmations, etc.).</p>
                <label className="block space-y-2">
                  <span className="text-sm font-semibold text-gray-700">Recipient Email</span>
                  <input
                    type="email"
                    value={emailForm.recipientEmail}
                    onChange={(e) => setEmailForm({ ...emailForm, recipientEmail: e.target.value })}
                    placeholder="admin@example.com"
                    className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                  />
                </label>
              </section>

              {/* SMTP Settings */}
              <section className="space-y-4">
                <h3 className="text-xl font-black text-gray-900">SMTP / Sender Settings</h3>
                <p className="text-sm text-gray-500">Configure the authenticated SMTP server used to send payment confirmation emails.</p>
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">SMTP Host</span>
                    <input
                      type="text"
                      value={emailForm.smtpHost}
                      onChange={(e) => setEmailForm({ ...emailForm, smtpHost: e.target.value })}
                      placeholder="smtp.gmail.com"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">SMTP Port</span>
                    <input
                      type="number"
                      value={emailForm.smtpPort}
                      onChange={(e) => setEmailForm({ ...emailForm, smtpPort: Number(e.target.value) })}
                      placeholder="587"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">SMTP Username</span>
                    <input
                      type="text"
                      value={emailForm.smtpUsername}
                      onChange={(e) => setEmailForm({ ...emailForm, smtpUsername: e.target.value })}
                      placeholder="your-email@gmail.com"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">SMTP Password / App Password</span>
                    <input
                      type="text"
                      value={emailForm.smtpPassword}
                      onChange={(e) => setEmailForm({ ...emailForm, smtpPassword: e.target.value })}
                      placeholder="16-character app password"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">Encryption</span>
                    <select
                      value={emailForm.smtpEncryption}
                      onChange={(e) => setEmailForm({ ...emailForm, smtpEncryption: e.target.value as 'tls' | 'ssl' | 'none' })}
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    >
                      <option value="tls">TLS (Port 587)</option>
                      <option value="ssl">SSL (Port 465)</option>
                      <option value="none">None</option>
                    </select>
                  </label>
                </div>
              </section>

              {/* Sender Info */}
              <section className="space-y-4">
                <h3 className="text-xl font-black text-gray-900">Sender Information</h3>
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">Sender Email</span>
                    <input
                      type="email"
                      value={emailForm.senderEmail}
                      onChange={(e) => setEmailForm({ ...emailForm, senderEmail: e.target.value })}
                      placeholder="noreply@yourdomain.com"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    />
                    <span className="text-xs text-gray-400">Must match your authenticated SMTP email for Gmail.</span>
                  </label>
                  <label className="block space-y-2">
                    <span className="text-sm font-semibold text-gray-700">Sender Name</span>
                    <input
                      type="text"
                      value={emailForm.senderName}
                      onChange={(e) => setEmailForm({ ...emailForm, senderName: e.target.value })}
                      placeholder="MamePilot"
                      className="w-full rounded-xl border border-gray-200 px-4 py-3 text-sm font-medium text-gray-900 outline-none focus:border-[#0f2f57]"
                    />
                  </label>
                </div>
              </section>
            </div>
          )}
        </div>
      </div>
    </div>
  );
};

export default DeveloperSettings;
