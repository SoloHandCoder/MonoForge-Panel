import { cn, Main, type ViewProps } from '@/sdk/theme';
import NoticeStack from './NoticeStack';

/** A full-height page: the announcements and the sign-in form, centred on the plain ground. */
export default function AuthLayout({ model, className, children }: ViewProps<'layout.auth'>) {
    return (
        <div className={cn('flex min-h-screen items-center justify-center px-4 py-10', className)}>
            <Main className='w-full'>
                <NoticeStack
                    notices={model.notices}
                    onDismiss={model.dismissNotice}
                    className='mx-auto mb-4 w-full max-w-sm'
                />
                {children}
            </Main>
        </div>
    );
}
