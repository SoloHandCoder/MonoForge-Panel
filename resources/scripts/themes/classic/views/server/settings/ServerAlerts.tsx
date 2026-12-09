import { useState } from 'react';
import { Button, Card, Input, Label, Spinner, Switch } from '@/sdk';
import type { ViewProps } from '@/sdk/theme';

/** Crash and downtime alerts: the owner's alert emails and the server's Discord webhook. */
export default function ServerAlerts({ model, className }: ViewProps<'server.alerts'>) {
    const [url, setUrl] = useState('');

    if (!model.allowed) {
        return null;
    }

    const typed = url.trim();
    const busy = model.saving || model.testing;

    const save = async () => {
        if (await model.saveWebhook(typed)) {
            setUrl('');
        }
    };

    return (
        <Card title='Crash alerts' className={className}>
            {model.loading ? (
                <div className='flex justify-center py-4'>
                    <Spinner size='small' />
                </div>
            ) : (
                <>
                    <p className='text-sm'>
                        You get a notice in the panel when this server crashes, fails to start or goes offline
                        unexpectedly, and another when it is back online.
                    </p>
                    <div className='mt-6'>
                        <Switch
                            checked={model.email}
                            disabled={busy}
                            label='Email me too'
                            description='For every server you own.'
                            onChange={(checked) => void model.setEmail(checked)}
                        />
                    </div>
                    <div className='mt-6'>
                        <Label htmlFor='alerts-discord-webhook'>Discord webhook</Label>
                        {model.webhookSet && (
                            <p className='mb-2 text-sm'>
                                Alerts are posted to <span className='font-medium'>{model.webhookHint}</span>.
                            </p>
                        )}
                        <Input
                            id='alerts-discord-webhook'
                            type='url'
                            inputMode='url'
                            autoComplete='off'
                            spellCheck={false}
                            placeholder='https://discord.com/api/webhooks/...'
                            value={url}
                            onChange={(event) => setUrl(event.currentTarget.value)}
                        />
                        <p className='mt-2 text-xs text-muted-foreground'>
                            In Discord: channel settings, Integrations, Webhooks, Copy Webhook URL.
                            {model.webhookSet ? ' Paste a new one to replace the saved webhook.' : ''}
                        </p>
                        <div className='mt-4 flex flex-wrap justify-end gap-2'>
                            {model.webhookSet && (
                                <Button.Danger
                                    size='small'
                                    isSecondary
                                    disabled={busy}
                                    onClick={() => void model.saveWebhook(null)}
                                >
                                    Remove
                                </Button.Danger>
                            )}
                            <Button.Text
                                size='small'
                                disabled={busy || (typed === '' && !model.webhookSet)}
                                isLoading={model.testing}
                                onClick={() => void model.testWebhook(typed === '' ? null : typed)}
                            >
                                Send test
                            </Button.Text>
                            <Button
                                size='small'
                                disabled={busy || typed === ''}
                                isLoading={model.saving}
                                onClick={() => void save()}
                            >
                                Save
                            </Button>
                        </div>
                    </div>
                </>
            )}
        </Card>
    );
}
