import {
    flexRender,
    getCoreRowModel,
    getExpandedRowModel,
    getFilteredRowModel,
    getSortedRowModel,
    useReactTable,
} from '@tanstack/react-table'
import { useMemo, useState, Fragment } from '@wordpress/element'
import { classNames } from '../../../utils/classHelper'
import { ChevronDownIcon, ChevronRightIcon, ChevronUpIcon } from '@heroicons/react/20/solid'
import TableHeader from './TableHeader';
import { filterRows } from '../../../utils/filterRows';
import { useDispatch } from 'react-redux';
import { fetchOrders } from '../../../redux/ordersSlice';
import { PlaceholderIcon } from '../inventory/table/Icons';



function Table({ data }) {
    const dispatch = useDispatch()
    const [globalFilter, setGlobalFilter] = useState('');
    const [sorting, setSorting] = useState([]);
    const [expanded, setExpanded] = useState({});

    console.log(data)

    const columns = useMemo(
        () => [
            {
                id: 'expander',
                width: 50,
                cell: ({ row }) => {
                    // Check if the row can be expanded
                    if (!row.getCanExpand()) {
                        return null;
                    }
                    return (
                        <button type="button" onClick={() => {
                            setExpanded(old => ({
                                ...old,
                                [row.id]: !old[row.id]
                            }));
                        }}>
                            {row.getIsExpanded() ? (
                                <ChevronDownIcon className='w-4 h-4 text-black' />
                            ) : (
                                <ChevronRightIcon className='w-4 h-4 text-black' />
                            )}
                        </button>
                    );
                },
            },
            {
                accessorKey: 'id',
                header: () => 'ID',
                enableSorting: true,
            },
            {
                accessorKey: 'date',
                header: () => 'Order Created',

                enableSorting: true,
            },
            {
                accessorKey: 'status',
                header: () => 'Order Status',
                cell: ({ getValue }) => {
                    const value = getValue();
                    return <span className={classNames('capitalize inline-flex items-center gap-x-1.5 rounded-md px-2 py-1 text-xs font-medium', value === 'pending' ? 'bg-orange-100 text-orange-700' : value === 'completed' ? 'bg-green-100 text-green-700' : value === 'processing' ? 'bg-sky-100 text-sky-700' : 'bg-gray-100 text-gray-700')}><svg className="h-1.5 w-1.5 mt-[2px]" viewBox="0 0 6 6" aria-hidden="true" fill='currentColor'>
                        <circle cx={3} cy={3} r={3} />
                    </svg>{value}</span>
                },
                enableSorting: true,
            },
            {
                accessorKey: 'customer',
                header: () => 'Customer',
                cell: ({ getValue }) => {
                    const value = getValue();
                    return <span>{value.first_name ? value.first_name : 'Guest'} {value.last_name}</span>
                },
                enableSorting: true,
            },
            {
                accessorKey: 'total',
                header: () => 'Order Total',
                cell: ({ getValue }) => {
                    return <span>${getValue()}</span>
                },
                enableSorting: true,
            },
            {
                accessorKey: 'sync_statuc',
                header: () => 'Sync Status',
                cell: ({ getValue }) => {
                    return <span className="inline-flex items-center gap-x-1.5 rounded-md bg-red-100 px-2 py-1 text-xs font-medium text-red-700">
                        <svg className="h-1.5 w-1.5 fill-red-500" viewBox="0 0 6 6" aria-hidden="true">
                            <circle cx={3} cy={3} r={3} />
                        </svg>
                        Not synced
                    </span>
                },
                enableSorting: true,
            },
            {
                id: 'actions',
                colSpan: 2,
                cell: ({ row }) => {
                    return (
                        <div className="flex items-center justify-end gap-2">
                            <a
                                className="rounded  px-2 py-1 text-xs font-semibold text-sky-500 border-sky-500 border hover:border-sky-200 shadow-sm  hover:text-sky-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-600 cursor-pointer"
                                href={`/wp-admin/post.php?post=${row.original.id}&action=edit`}
                                target="_blank"
                            >
                                View Woo Order
                            </a>
                            <button
                                type="button"
                                className="rounded bg-sky-600 px-2 py-1 text-xs font-semibold text-white shadow-sm hover:bg-sky-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-600"
                            >
                                Sync to Square
                            </button>
                        </div>
                    );
                }
            }
        ], [])
    const table = useReactTable({
        data,
        columns,
        state: {
            sorting,
            globalFilter,
            expanded
        },
        filterFns: {
            custom: filterRows,
        },
        onSortingChange: setSorting,
        onExpandedChange: setExpanded,
        globalFilterFn: 'custom',
        onGlobalFilterChange: setGlobalFilter,
        getCoreRowModel: getCoreRowModel(),
        getSortedRowModel: getSortedRowModel(),
        getFilteredRowModel: getFilteredRowModel(),
        getExpandedRowModel: getExpandedRowModel(),
        onSortingChange: setSorting,
        onGlobalFilterChange: setGlobalFilter,
        debugTable: true,
    })

    return (
        <>
            <TableHeader fetchOrders={() => dispatch(fetchOrders({ forceRefresh: true }))} setGlobalFilter={setGlobalFilter} globalFilter={globalFilter} />
            <table className='w-full'>
                <thead className='border-b border-gray-900/10 text-sm leading-6 text-gray-900'>
                    {table.getHeaderGroups().map(headerGroup => (
                        <tr key={headerGroup.id}>
                            {headerGroup.headers.map(header => {
                                return (
                                    <th key={header.id} colSpan={header.colSpan} className='p-2 font-bold text-left'>
                                        {header.isPlaceholder ? null : (
                                            <div
                                                {...{
                                                    className: header.column.getCanSort()
                                                        ? 'cursor-pointer select-none'
                                                        : '',
                                                    onClick: header.column.getToggleSortingHandler(),
                                                }}
                                            >
                                                {flexRender(
                                                    header.column.columnDef.header,
                                                    header.getContext()
                                                )}
                                                {{
                                                    asc: <ChevronUpIcon className='w-4 h-4 inline-block ml-1' />,
                                                    desc: <ChevronDownIcon className='w-4 h-4 inline-block ml-1' />,
                                                }[header.column.getIsSorted()] ?? null}
                                            </div>
                                        )}
                                    </th>
                                )
                            })}
                        </tr>
                    ))}
                </thead>
                <tbody className='divide-y divide-gray-200'>
                    {table.getRowModel().rows.map(row => (
                        <Fragment key={row.id}>
                            <tr
                                className='cursor-pointer'
                                onClick={() => {
                                    // Toggle the expanded state for this row
                                    table.setExpanded(old => ({
                                        ...old,
                                        [row.id]: !old[row.id]
                                    }));
                                }}
                            >
                                {row.getVisibleCells().map(cell => {
                                    if (cell.column.id === 'expander') {
                                        // Chevron cell with its own click event
                                        // Prevent event bubbling to avoid triggering the row's onClick
                                        return (
                                            <td
                                                key={cell.id}
                                                className='py-4 px-2'
                                                onClick={(e) => {
                                                    e.stopPropagation(); // Stop the event from bubbling up to the row
                                                    table.setExpanded(old => ({
                                                        ...old,
                                                        [row.id]: !old[row.id]
                                                    }));
                                                }}
                                            >
                                                <button type="button" aria-label="Expand row">
                                                    {row.getIsExpanded() ? (
                                                        <ChevronDownIcon className='w-4 h-4 text-black' />
                                                    ) : (
                                                        <ChevronRightIcon className='w-4 h-4 text-black' />
                                                    )}
                                                </button>
                                            </td>
                                        );
                                    }

                                    // Render other cells normally
                                    return (
                                        <td key={cell.id} className='py-4 px-2 text-gray-600'>
                                            {flexRender(cell.column.columnDef.cell, cell.getContext())}
                                        </td>
                                    );
                                })}
                            </tr>
                            {row.getIsExpanded() && (
                                <tr>
                                    <td colSpan={100} className=""> {/* Adjust the colSpan based on your table's columns */}
                                        <div className="p-6 mb-4 grid md:grid-cols-12 w-full gap-10 bg-slate-50 rounded-b-xl">
                                            <div className='md:col-span-6'>
                                                <p className='font-semibold text-lg mb-4'>Order Line Items</p>
                                                <ul className='divide-y divide-gray-200'>
                                                    {row.original.line_items.map(item => {
                                                        return <li key={item.product_id} className='flex gap-2 items-center py-2'>
                                                            {item.image ? <img src={item.image} className='w-12 h-12 object-contain rounded-lg' /> : <div className='w-12 h-12 object-contain rounded-lg bg-white flex items-center justify-center'>
                                                                <PlaceholderIcon />
                                                            </div>}
                                                            <div>
                                                                <p className='font-semibold'>{item.product_name}</p>
                                                                <p>SKU: <span className='text-sky-500'>{item.sku}</span></p>
                                                                <p>Square product ID: <span className={`${item.square_product_id.length > 0 ? 'text-sky-500' : 'text-red-500'}`}>{item.square_product_id.length > 0 ? item.square_product_id : 'Not Linked'}</span></p>
                                                                <p>Price: ${item.price} x  {item.quantity} | Total cost: ${item.total}</p>
                                                            </div>
                                                        </li>
                                                    })}
                                                </ul>

                                            </div>
                                            <div className='md:col-span-6'>
                                                <p className='font-semibold text-lg mb-4'>Order Totals</p>
                                                <ul className='w-fulldivide-y divide-slate-100'>
                                                    <li className="flex justify-between">Subtotal: <strong>${row.original.order_subtotal.toFixed(2)}</strong></li>
                                                    <li className="flex justify-between">Discount Total: <strong>-${row.original.discount_total}</strong></li>
                                                    <li className="flex justify-between">Shipping Total: <strong>${row.original.shipping_total}</strong></li>
                                                    <li className="flex justify-between">Total Tax: <strong>${row.original.total_tax}</strong></li>
                                                    <li className="flex justify-between">Total: <strong>${row.original.total}</strong></li>
                                                </ul>
                                                <p className='font-semibold text-lg mb-4 mt-8'>Customer Details</p>
                                                <ul className='divide-y divide-slate-100'>
                                                    <li className="flex justify-between">First Name: <span className='text-left  font-bold'>{row.original.customer.first_name}</span></li>
                                                    <li className="flex justify-between">Last Name: <span className='text-left font-bold'>{row.original.customer.last_name}</span></li>
                                                    <li className="flex justify-between">Email: <span className='text-left  font-bold'>{row.original.customer.email}</span></li>
                                                    <li className="flex justify-between">Phone: <span className='text-left  font-bold'>{row.original.customer.phone}</span></li>
                                                </ul>
                                            </div>
                                            <div className='md:col-span-full'>
                                            <p className='font-semibold text-lg mb-4'>Square Order Details</p>
                                            <p>Sync this order with Square to view orders details provided by Square</p>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            )}
                        </Fragment>
                    ))}
                </tbody>

            </table>
        </>

    )
}

export default Table