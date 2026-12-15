import { __ } from '@wordpress/i18n';

import type { NetworkAdminData } from '@/apps/network-admin/types';
import type { ConnectStatus } from '@/shared/api/connect';
import { Header } from '@/apps/admin/components/Header';
import { PageHeader, PageTabs, type NavigationPage } from '@/apps/admin/components/PageLayout';
import { usePageHash } from '@/apps/admin/hooks/usePageHash';
import { Section } from '@/shared/components/adminSurface';
import { SettingsScopeSection } from '@/apps/network-admin/SettingsScopeSection';
import { NetworkConnection } from '@/apps/network-admin/NetworkConnection';
import { NetworkOverview } from '@/apps/network-admin/NetworkOverview';
import { SitesTable } from '@/apps/network-admin/SitesTable';

const NETWORK_TABS = ['overview', 'subsites', 'settings'];

export const NetworkAdmin = ({ data }: { data: NetworkAdminData }) =>
{
    const { activePageName: activeTabName, onSelectPage: onSelectTab } = usePageHash(NETWORK_TABS, 'overview');

    const status = { connected: data.connection.connected, accountLabel: data.connection.accountLabel, pro: data.connection.pro } as ConnectStatus;

    return (
        <div className="translatewp-app-root w-full flex flex-col gap-6 pb-24">
            <Header status={status} />
            <div className="px-4 md:px-6">
            <div className="bg-white rounded-lg">
            <PageHeader
                title={__('Network settings', 'translate')}
                description={__('Manage TranslateWP across every subsite in this network.', 'translate')}
            />
            <PageTabs
                tabs={[
                    {
                        name: 'overview',
                        title: __('Overview', 'translate'),
                        content: <NetworkOverview data={data} subsitesHref="#subsites" />,
                    },
                    {
                        name: 'subsites',
                        title: __('Sites', 'translate'),
                        content: (
                            <Section
                                heading={__('Sites', 'translate')}
                                description={__('Connection, setup, languages, and direct controls for every site.', 'translate')}
                            >
                                <SitesTable subsites={data.subsites} />
                            </Section>
                        ),
                    },
                    {
                        name: 'settings',
                        title: __('Settings', 'translate'),
                        content: (
                            <SettingsScopeSection
                                scope={data.scope}
                                form={{ url: data.actions.url, action: data.actions.scope, nonce: data.actions.nonces.scope }}
                                account={<NetworkConnection data={data} />}
                                proActive={data.connection.pro.active}
                            />
                        ),
                    },
                ] as NavigationPage[]}
                activeTabName={activeTabName}
                onSelect={onSelectTab}
                bodyClassName="gap-10 pt-6 md:pt-8"
            />
            </div>
            </div>
        </div>
    );
};
