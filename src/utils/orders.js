import apiFetch from "@wordpress/api-fetch";
import { toast } from 'react-toastify';

export const getWooOrders = async (page = 1, perPage = 10) => {
    const id = toast.loading('Retrieving Woo Orders');
    try {
        const response = await apiFetch({ path: `/sws/v1/orders` });

        if (response.status === 501 || response.message) {
            toast.update(id, { render: `Error fetching orders: ${response.message || 'Server error'}`, type: "error", isLoading: false, closeOnClick: true, autoClose: 5000 });
            throw new Error(response.message || 'Server error');
        }

        toast.update(id, {
            render: 'Orders Received',
            type: 'success',
            isLoading: false,
            autoClose: 2000,
            hideProgressBar: false,
            closeOnClick: true,
        });

        return { status: 'success', data: response };
    } catch (error) {
        toast.update(id, { render: `Error fetching orders: ${error.error}`, type: "error", isLoading: false, closeOnClick: true, autoClose: 5000 });
        console.error("Error fetching orders:", error);
        throw error;
    }
};
