interface Window {
	wp: any;
	wpMemConfig?: any;
	wpMemDataViews?: any;
	wpMemAccountConfig?: any;
	wpMemOwnershipConfig?: any;
	wpMemHelpers?: any;
}

declare module '@wordpress/components';
declare module '@wordpress/icons';
declare module '@wordpress/primitives';

declare module '@wordpress/element' {
	export class Component {
		constructor(props: any);
		props: any;
		state: any;
		context: any;
		refs: any;
		setState(state: any, callback?: () => void): void;
		forceUpdate(callback?: () => void): void;
		render(): any;
	}
	export function createContext(defaultValue: any): any;
	export function createPortal(children: any, container: any, key?: any): any;
	export function createRef(): { current: any };
	export function createRoot(container: any): { render(children: any): void };
	export function useCallback(callback: any, deps?: any): any;
	export function useContext(context: any): any;
	export function useEffect(effect: any, deps?: any): void;
	export function useId(): string;
	export function useLayoutEffect(effect: any, deps?: any): void;
	export function useMemo(factory: any, deps?: any): any;
	export function useReducer(reducer: any, initial: any, init?: any): [any, any];
	export function useRef(initial?: any): { current: any };
	export function useState(initial?: any): [any, any];
}
