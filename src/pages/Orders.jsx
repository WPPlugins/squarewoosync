import { useEffect, useState } from '@wordpress/element';
import { useDispatch, useSelector } from 'react-redux';
import { fetchOrders } from '../redux/ordersSlice';
import { ArrowPathIcon } from '@heroicons/react/20/solid';
import TableHeader from '../components/features/orders/TableHeader';
import Table from '../components/features/orders/Table';
import InvLoading from '../components/features/orders/InvLoading';
import useMenuFix from '../components/hooks/useMenuFix';


export default function Orders() {
	useMenuFix();

	const dispatch = useDispatch();
	const { data, loading, error } = useSelector( ( state ) => state.orders );

	useEffect( () => {
		dispatch( fetchOrders() );
	}, [ dispatch ] );

	return (
		<>
			<div className="bg-white dark:bg-transparent dark:border dark:border-zinc-700 p-6 rounded-xl not-prose mb-6">
				<header className="mb-2 col-span-full flex flex-col text-center">
					<p className="text-sm font-medium text-sky-500 dark:text-sky-400">
						squarewoosync
					</p>
					<h1 className="text-3xl tracking-tight text-slate-900 font-bold dark:text-zinc-100 flex items-center gap-2 justify-center">
						Orders{ ' ' }
						<span class="inline-flex items-center gap-x-1.5 rounded-full bg-purple-100 px-2 py-1 text-xs font-medium text-purple-700">
							<svg
								class="h-1.5 w-1.5 fill-purple-500"
								viewBox="0 0 6 6"
								aria-hidden="true"
							>
								<circle cx="3" cy="3" r="3" />
							</svg>
							BETA
						</span>
					</h1>
					<p className="text-lg text-gray-600 mt-2 dark:text-zinc-100">
						Introducing our latest and greatest feature, now in
						beta: Seamless Square Order Integration! With a press of
						a magic button, your order not only zips into Square,
						creating a shiny new transaction and customer profile
						but also lines up neatly for fulfillment. We're rolling
						out the red carpet for you to join the beta party. Your
						mission, should you choose to accept it, involves diving
						into this new feature, giving it a whirl, and sharing
						your invaluable feedback to help us sprinkle extra pixie
						dust where needed.
					</p>
				</header>
			</div>
			<div className="flex gap-6 justify-between">
				<div className="bg-white rounded-xl overflow-hidden p-6 w-6/12">
					<h2 className="font-semibold text-xl text-sky-500">
						How it works
					</h2>
					<p className="max-w-lg text-left text-base mt-2">
						Integrating your orders with Square seamlessly generates
						both a transaction and a customer profile. For orders
						that require fulfillment, such as shipping, they will
						automatically appear on Square's Orders page. This
						integration allows you to efficiently manage and fulfill
						your orders directly within Square.
					</p>
				</div>
				<div className="bg-white rounded-xl overflow-hidden p-6 w-6/12">
					<h2 className="font-semibold text-xl text-sky-500">
						Getting started
					</h2>
					<ol className="list-decimal ml-4 text-base mt-2">
						<li>
							Use the table below and find the order you'd like to
							sync with Square. Only processing and completed
							orders can be synced to Square.
						</li>
						<li>
							Click on View details and then click Sync to Square
						</li>
						<li>
							Your order will be synced to Square and will display
							Squares order details once successful.
						</li>
					</ol>
					<p className="text-base">
						Automatic syncing can be setup under settings (pro only)
					</p>
				</div>
			</div>

			<div className="bg-white rounded-xl overflow-hidden mt-6">
				{ loading && <InvLoading /> }
				{ ! loading && ! error && (
					<div className="sm:px-6 px-4">
						{ data && data.length > 0 ? (
							<Table data={ data.filter(order => order !== null) }  />
						) : (
							<div>No orders found.</div>
						) }
					</div>
				) }
				{ ! loading && error && (
					<div className="sm:px-6 px-4 py-5">
						Unable to fetch orders: { error }
					</div>
				) }
			</div>
		</>
	);
}
