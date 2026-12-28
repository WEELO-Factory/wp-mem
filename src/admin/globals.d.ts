interface WpMemAdminConfig {
	canManageSettings?: boolean;
	canListUsers?: boolean;
	canCreateUsers?: boolean;
	canRemoveUsers?: boolean;
	canAccess?: boolean;
}

interface WpMemConfig {
	siteName?: string;
	userName?: string;
	userLogin?: string;
	userId?: number;
	siteId?: number;
	canCreate?: boolean;
	canCreatePost?: boolean;
	canEditPages?: boolean;
	canPublishPages?: boolean;
	canManageBackups?: boolean;
	canExportWorkspace?: boolean;
	canManageGuests?: boolean;
	canBrowseWiki?: boolean;
	hasAccessibleWiki?: boolean;
	initialId?: number;
	restRoot?: string;
	nonce?: string;
	adminUrl?: string;
	pluginUrl?: string;
	pluginVersion?: string;
	workspaceUrl?: string;
	nativeUrl?: string;
	modules?: unknown[];
	admin?: WpMemAdminConfig;
	[key: string]: unknown;
}

interface WpMemApiFetchOptions {
	path?: string;
	url?: string;
	method?: string;
	data?: unknown;
	body?: unknown;
	headers?: Record<string, string>;
	signal?: AbortSignal;
	parse?: boolean;
	[key: string]: unknown;
}

interface WpMemCommandLoader {
	name: string;
	hook: (args: { search?: string }) => unknown;
}

interface WpMemCommands {
	CommandMenu?: import('react').ComponentType<Record<string, unknown>>;
	useCommands?: (commands: unknown) => void;
	useCommandLoader?: (loader: WpMemCommandLoader) => void;
}

interface WpMemGlobal {
	apiFetch: (options?: WpMemApiFetchOptions) => Promise<unknown>;
	commands?: WpMemCommands;
	[key: string]: unknown;
}

interface WpMemDialogConfig {
	Dialog?: import('react').ComponentType<Record<string, unknown>>;
	initial?: unknown;
	[key: string]: unknown;
}

type WpMemDataViewsComponent = import('react').ComponentType<Record<string, unknown>> & {
	Search?: import('react').ComponentType<Record<string, unknown>>;
	FiltersToggle?: import('react').ComponentType<Record<string, unknown>>;
	ViewConfig?: import('react').ComponentType<Record<string, unknown>>;
	FiltersToggled?: import('react').ComponentType<Record<string, unknown>>;
	Footer?: import('react').ComponentType<Record<string, unknown>>;
};

interface WpMemDataViewsGlobal {
	DataViews?: WpMemDataViewsComponent;
	RecordForm?: import('react').ComponentType<Record<string, unknown>>;
	Records?: import('react').ComponentType<Record<string, unknown>>;
	[key: string]: unknown;
}

interface WpMemHelpersGlobal {
	[key: string]: unknown;
}

interface Window {
	wp: WpMemGlobal;
	wpMemConfig?: WpMemConfig;
	wpMemDataViews?: WpMemDataViewsGlobal;
	wpMemAccountConfig?: WpMemDialogConfig;
	wpMemOwnershipConfig?: WpMemDialogConfig;
	wpMemHelpers?: WpMemHelpersGlobal;
}

declare module '@wordpress/components';
declare module '@wordpress/icons';
declare module '@wordpress/primitives';

declare module '@wordpress/element' {
	export class Component<P = {}, S = {}> extends React.Component<P, S> {}
	export function createContext<T>(defaultValue: T): React.Context<T>;
	export function createPortal(
		children: React.ReactNode,
		container: Element | DocumentFragment,
		key?: React.Key | null,
	): React.ReactPortal;
	export function createRef<T>(): React.RefObject<T>;
	export function createRoot(container: Element | DocumentFragment): {
		render(children: React.ReactNode): void;
		unmount(): void;
	};
	export function useCallback<A extends unknown[], R>(callback: (...args: A) => R, deps: React.DependencyList): (...args: A) => R;
	export function useContext<T>(context: React.Context<T>): T;
	export function useEffect(effect: React.EffectCallback, deps?: React.DependencyList): void;
	export function useId(): string;
	export function useLayoutEffect(effect: React.EffectCallback, deps?: React.DependencyList): void;
	export function useMemo<T>(factory: () => T, deps: React.DependencyList): T;
	export function useReducer<S, A>(reducer: (state: S, action: A) => S, initialState: S): [S, React.Dispatch<A>];
	export function useReducer<S, A, I>(
		reducer: (state: S, action: A) => S,
		initialArg: I,
		init: (arg: I) => S,
	): [S, React.Dispatch<A>];
	export function useRef<T>(initialValue: T): React.MutableRefObject<T>;
	export function useRef<T>(initialValue: T | null): React.RefObject<T>;
	export function useRef<T = undefined>(initialValue?: undefined): React.MutableRefObject<T | undefined>;
	export function useState<S>(initialState: S | (() => S)): [S, React.Dispatch<React.SetStateAction<S>>];
	export function useState<S = undefined>(
		initialState?: undefined,
	): [S | undefined, React.Dispatch<React.SetStateAction<S | undefined>>];
}
