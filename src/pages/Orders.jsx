import { useEffect, useState } from "@wordpress/element"
import { useDispatch, useSelector } from 'react-redux';
import { fetchOrders } from "../redux/ordersSlice";
import { ArrowPathIcon, CheckIcon } from "@heroicons/react/20/solid";
import TableHeader from "../components/features/orders/TableHeader";
import Table from "../components/features/orders/Table";
import InvLoading from "../components/features/orders/InvLoading";
import useMenuFix from "../components/hooks/useMenuFix";


export default function Orders() {
    useMenuFix()

    // const dispatch = useDispatch();
    // const { data, loading, error } = useSelector((state) => state.orders);


    // useEffect(() => {
    //     dispatch(fetchOrders());
    // }, [dispatch]);

    return (
        <div className="bg-white rounded-xl shadow-lg overflow-hidden mt-10">
            <div className="bg-white py-12 sm:py-32">
                <div className="mx-auto max-w-7xl px-6 lg:px-8">
                    <div className="mx-auto grid max-w-2xl grid-cols-1 gap-x-8 gap-y-16 sm:gap-y-20 lg:mx-0 lg:max-w-none lg:grid-cols-3">
                        <div className="col-span-full text-center max-w-md mx-auto">
                            <h2 className="text-base font-semibold leading-7 text-sky-600">Coming Soon</h2>
                            <p className="mt-2 text-3xl font-bold tracking-tight text-gray-900 sm:text-4xl">Sync Orders</p>
                            <p className="mt-6 text-base leading-7 text-gray-600">
                                Transform the way you manage your online and offline sales with our upcoming WooCommerce to Square Order Sync feature. Designed to seamlessly integrate your WooCommerce store with the Square payment system, this powerful feature will ensure that your orders and sales records are perfectly synchronized.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}