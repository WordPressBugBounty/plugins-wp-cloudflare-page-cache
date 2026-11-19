import Card, { CardContent, CardHeader } from "@/components/Card";
import { cn } from "@/lib/utils";
import { CacheRuleStatus, useDashboardStore } from "@/store/dashboardStore";
import { useSettingsStore } from "@/store/optionsStore";
import { __ } from "@wordpress/i18n";

const ACTIVE_COLOR = 'text-green-600 dark:text-green-400';
const PROBLEM_COLOR = 'text-destructive';
const PENDING_COLOR = 'text-foreground/60';

/**
 * "Active" only once Cloudflare confirms this site's Cache Rule; the saved settings alone cannot.
 */
const getCloudflareCachingStatus = (
  ruleOn: boolean,
  liveStatus: CacheRuleStatus
): { value: string; color: string } => {
  if (!ruleOn) {
    return { value: __('Inactive', 'wp-cloudflare-page-cache'), color: PROBLEM_COLOR };
  }

  if (liveStatus === 'problem') {
    return { value: __('Rule needs repair', 'wp-cloudflare-page-cache'), color: PROBLEM_COLOR };
  }

  if (liveStatus === 'ok') {
    return { value: __('Active', 'wp-cloudflare-page-cache'), color: ACTIVE_COLOR };
  }

  if (liveStatus === 'unverified') {
    return { value: __('Not verified', 'wp-cloudflare-page-cache'), color: PROBLEM_COLOR };
  }

  return { value: __('Checking…', 'wp-cloudflare-page-cache'), color: PENDING_COLOR };
};

const SidebarSystemStatus = () => {
  const { hasOverdueJobs } = window.SPCDash;
  const { cloudflareConnected, cacheEngineOperational, isToggleOn } = useSettingsStore();
  const { cacheRuleStatus } = useDashboardStore();
  const cloudflareRuleOn = cloudflareConnected && isToggleOn('enable_cache_rule');
  const cloudflareCaching = getCloudflareCachingStatus(cloudflareRuleOn, cacheRuleStatus);

  const data = [
    {
      label: __('Cache Engine', 'wp-cloudflare-page-cache'),
      value: cacheEngineOperational ?
        __('Enabled', 'wp-cloudflare-page-cache') :
        __('Disabled', 'wp-cloudflare-page-cache'),
      color: cacheEngineOperational ?
        'text-green-600 dark:text-green-400' :
        'text-destructive'
    },
    {
      label: __('Background Tasks', 'wp-cloudflare-page-cache'),
      value: hasOverdueJobs ?
        __('Overdue', 'wp-cloudflare-page-cache') :
        __('Running', 'wp-cloudflare-page-cache'),
      color: hasOverdueJobs ?
        'text-destructive' :
        'text-green-600 dark:text-green-400'
    },
    {
      label: __('Cloudflare Caching', 'wp-cloudflare-page-cache'),
      value: cloudflareCaching.value,
      color: cloudflareCaching.color
    }
  ];
  return (
    <Card>
      <CardHeader>
        <h3 className="font-semibold text-base">
          {__('System', 'wp-cloudflare-page-cache')}
        </h3>
      </CardHeader>
      <CardContent className="space-y-3">

        {data.map((item) => (
          <div
            key={item.label}
            className="flex items-center justify-between text-sm"
          >
            <span className="text-foreground/80">
              {item.label}
            </span>
            <span className={cn('font-medium', item.color)}>
              {item.value}
            </span>
          </div>
        ))}

      </CardContent>
    </Card>
  )
}

export default SidebarSystemStatus;