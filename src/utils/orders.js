import apiFetch from '@wordpress/api-fetch';
import { toast } from 'react-toastify';

// Utility function to recursively fetch orders
async function fetchOrders(page = 1, perPage = 20, allOrders = []) {
  try {
    const response = await apiFetch({
      path: `/sws/v1/orders?page=${page}&per_page=${perPage}`,
    });

    if (response.status === 501 || response.message) {
      throw new Error(response.message || 'Server error');
    }

    // Concatenate current page orders to the list of all orders
    allOrders = allOrders.concat(response.orders);

    // If the current page is the last page, return all fetched orders
    if (page >= response.max_num_pages) {
      return allOrders;
    }

    // Otherwise, fetch the next page
    return fetchOrders(page + 1, perPage, allOrders);
  } catch (error) {
    throw error;
  }
}

// Main function to get all Woo orders
export const getWooOrders = async (perPage = 20) => {
  const id = toast.loading('Retrieving Woo Orders');
  try {
    // Fetch orders recursively
    const orders = await fetchOrders(1, perPage);

    toast.update(id, {
      render: 'Orders Received',
      type: 'success',
      isLoading: false,
      autoClose: 2000,
      hideProgressBar: false,
      closeOnClick: true,
    });

    return { status: 'success', data: orders };
  } catch (error) {
    toast.update(id, {
      render: `Error fetching orders: ${error.message || 'Server error'}`,
      type: 'error',
      isLoading: false,
      closeOnClick: true,
      autoClose: 5000,
    });
    console.error('Error fetching orders:', error);
    throw error;
  }
};
