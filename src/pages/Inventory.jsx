/**
 * External dependencies
 */
import { useState, useCallback, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { toast } from 'react-toastify';
import { useDispatch, useSelector } from 'react-redux';
import useMenuFix from '../components/hooks/useMenuFix';

/**
 * Internal dependencies
 */
import InvEmptyState from '../components/features/inventory/InvEmptyState';
import InvLoading from '../components/features/inventory/InvLoading';
import InventoryTable from '../components/features/inventory/table/InventoryTable';
import { setInventory } from '../redux/inventorySlice';

export default function Inventory() {
	const dispatch = useDispatch();
	const inventory = useSelector( ( state ) => state.inventory.items );
	const [ loading, setLoading ] = useState( false );
	const [ validToken, setValidToken ] = useState( false );

	useMenuFix();

	// Fetch inventory data and handle API response
	const getInventory = useCallback( async () => {
		setLoading( true );
		let id = toast.loading( 'Retrieving square inventory' );

		try {
			const response = await apiFetch( {
				path: '/sws/v1/square-inventory/',
			} );
			toast.update( id, {
				render: 'Inventory received',
				type: 'success',
				isLoading: false,
				autoClose: 2000,
				hideProgressBar: false,
				closeOnClick: true,
			} );
			dispatch( setInventory( response ) );
		} catch ( error ) {
			toast.update( id, {
				render: error.message,
				type: 'error',
				isLoading: false,
				autoClose: false,
				closeOnClick: true,
			} );
		} finally {
			setLoading( false );
		}
	}, [ dispatch ] );

	useEffect( () => {
		const getToken = async () => {
			try {
				const response = await apiFetch( {
					path: '/sws/v1/settings/access-token',
				} );
				console.log( response );
				if (
					response.access_token &&
					response.access_token.length > 0 &&
					response.access_token !== 'Token not set or empty'
				) {
					setValidToken( response.access_token );
				}
			} catch ( err ) {
				console.error( err );
			}
		};
		getToken();
	}, [] );

	return (
		<div className="bg-white rounded-xl overflow-hidden mt-10">
			{ ! inventory && ! loading && (
				<InvEmptyState
					getInventory={ getInventory }
					validToken={ validToken }
					loading={loading}
				/>
			) }
			{ loading && <InvLoading /> }
			{ inventory && ! loading && (
				<InventoryTable getInventory={ getInventory } />
			) }
		</div>
	);
}
