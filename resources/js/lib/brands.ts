import { usePage } from '@inertiajs/react';
import type { SharedProps } from './types';

/** Brands show in the app only when a company in view has more than one active brand (owner decision 2026-12-02). */
export const useShowBrands = (): boolean => usePage<SharedProps>().props.auth?.showBrands ?? false;
