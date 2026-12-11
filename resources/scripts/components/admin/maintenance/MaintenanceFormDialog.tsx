import { useQuery } from '@tanstack/react-query';
import { useStore } from '@tanstack/react-form';
import { allAdminNodesQueryOptions } from '@/api/admin/nodes/queries';
import {
    createAdminMaintenanceWindowInput,
    updateAdminMaintenanceWindowInput,
    useCreateAdminMaintenanceWindow,
    useUpdateAdminMaintenanceWindow,
    type AdminMaintenanceWindow,
} from '@/api/admin/maintenance/queries';
import {
    formValues,
    toIso,
    toRequestValues,
    validateEnd,
    validateText,
} from '@/components/admin/maintenance/maintenanceForm';
import Button from '@/components/elements/Button';
import { Dialog } from '@/components/elements/dialog';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import { Form, useAppForm } from '@/components/form';

interface Props {
    open: boolean;
    onClose: () => void;
    maintenance?: AdminMaintenanceWindow;
}

const scopeOptions = [
    { value: 'panel', label: 'The whole panel' },
    { value: 'nodes', label: 'Some nodes' },
];

export default function MaintenanceFormDialog({ open, onClose, maintenance }: Props) {
    const create = useCreateAdminMaintenanceWindow();
    const update = useUpdateAdminMaintenanceWindow();
    const nodes = useQuery({ ...allAdminNodesQueryOptions(), enabled: open });
    const nodeOptions = (nodes.data?.data ?? []).map(({ attributes }) => ({
        value: attributes.id,
        label: attributes.name,
    }));
    const form = useAppForm({
        defaultValues: formValues(maintenance),
        onSubmit: async ({ value }) => {
            try {
                if (maintenance) {
                    await update.mutateAsync(
                        updateAdminMaintenanceWindowInput(maintenance.attributes.id, toRequestValues(value))
                    );
                } else {
                    await create.mutateAsync(createAdminMaintenanceWindowInput(toRequestValues(value)));
                }

                onClose();
            } catch {
                // Error toast is handled by the mutation.
            }
        },
    });
    const isSubmitting = useStore(form.store, (state) => state.isSubmitting);
    const scope = useStore(form.store, (state) => state.values.scope);

    return (
        <Dialog
            open={open}
            title={maintenance ? 'Edit maintenance' : 'Plan maintenance'}
            preventExternalClose={isSubmitting}
            hideCloseIcon={isSubmitting}
            onClose={onClose}
        >
            <SpinnerOverlay visible={isSubmitting} />
            <Form form={form} className='m-0'>
                <div className='grid gap-5'>
                    <form.AppField
                        name='title'
                        validators={{ onChange: ({ value }) => validateText('Title', 191, value) }}
                    >
                        {(field) => (
                            <field.TextField
                                type='text'
                                label='Title'
                                description='The banner title, also read out in game.'
                                autoComplete='off'
                            />
                        )}
                    </form.AppField>
                    <form.AppField
                        name='message'
                        validators={{ onChange: ({ value }) => validateText('Message', 2000, value) }}
                    >
                        {(field) => (
                            <field.TextAreaField
                                label='Message'
                                description='What players see under the title and on the status page.'
                                rows={3}
                            />
                        )}
                    </form.AppField>
                    <form.AppField name='scope'>
                        {(field) => (
                            <field.SelectField
                                label='Affects'
                                description='The whole panel shows everyone the banner; some nodes only the players with a server on them.'
                                options={scopeOptions}
                            />
                        )}
                    </form.AppField>
                    {scope === 'nodes' && (
                        <form.AppField
                            name='nodes'
                            validators={{
                                onChangeListenTo: ['scope'],
                                onChange: ({ value, fieldApi }) =>
                                    fieldApi.form.getFieldValue('scope') === 'nodes' && value.length === 0
                                        ? 'Choose at least one node.'
                                        : undefined,
                            }}
                        >
                            {(field) => (
                                <field.MultiSelectField
                                    label='Nodes'
                                    description='Players see their own server names, never the node.'
                                    options={nodeOptions}
                                    placeholder={nodes.isPending ? 'Loading nodes…' : 'Choose nodes'}
                                />
                            )}
                        </form.AppField>
                    )}
                    <div className='grid gap-5 sm:grid-cols-2'>
                        <form.AppField
                            name='startsAt'
                            validators={{
                                onChange: ({ value }) => (toIso(value) ? undefined : 'The start is required.'),
                            }}
                        >
                            {(field) => (
                                <field.TextField
                                    type='datetime-local'
                                    label='Starts'
                                    description='The banner shows from 24 hours before.'
                                />
                            )}
                        </form.AppField>
                        <form.AppField
                            name='endsAt'
                            validators={{
                                onChangeListenTo: ['startsAt'],
                                onChange: ({ value, fieldApi }) =>
                                    validateEnd(fieldApi.form.getFieldValue('startsAt'), value),
                            }}
                        >
                            {(field) => (
                                <field.TextField type='datetime-local' label='Ends' description='It ends by itself.' />
                            )}
                        </form.AppField>
                    </div>
                    <form.AppField name='inGameWarnings'>
                        {(field) => (
                            <field.SwitchField
                                label='In-game warnings'
                                description='Tell the players on running servers 30, 10 and 1 minutes before the start.'
                            />
                        )}
                    </form.AppField>
                </div>
                <div className='mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end'>
                    <Button.Text type='button' isSecondary onClick={onClose}>
                        Cancel
                    </Button.Text>
                    <form.AppForm>
                        <form.SubmitButton>{maintenance ? 'Save changes' : 'Plan maintenance'}</form.SubmitButton>
                    </form.AppForm>
                </div>
            </Form>
        </Dialog>
    );
}
