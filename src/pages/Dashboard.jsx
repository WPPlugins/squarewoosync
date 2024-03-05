import Actions from '../components/Actions';
import Contact from '../components/features/dashboard/Contact';
import SyncLog from '../components/features/dashboard/logs/SyncLog';
import useMenuFix from '../components/hooks/useMenuFix';

export default function Dashboard() {
	useMenuFix();

	return (
		<div className="dashboard-grid">
			<div className="actions">
				<Actions />
			</div>
			<div className="log">
				<SyncLog />
			</div>
			<div className="support">
				<Contact />
			</div>
			<div className="pro">
				<div className="bg-white pt-9 pb-12 rounded-xl">
					<div className="mx-auto max-w-7xl px-6 lg:px-8">
						<div className="grid max-w-2xl grid-cols-1 gap-x-8 gap-y-8  ">
							<div>
								<h2 className="text-sm font-semibold leading-7 text-sky-600">
									SquareWooSync{ ' ' }
									<span className="inline-flex items-center rounded-md bg-purple-50 px-1.5 py-0.5 text-xs font-medium text-purple-700 ring-1 ring-inset ring-purple-700/10 whitespace-nowrap">
										PRO
									</span>
								</h2>
								<p className="text-xl font-bold tracking-tight text-gray-900">
									Pro Features
								</p>
								<p className="mt-2 text-sm leading-7 text-gray-600">
									Check out these pro features to boost your
									productivity
								</p>
							</div>
							<dl className="col-span-2 grid grid-cols-1 gap-x-8 gap-y-4 text-sm leading-7 text-gray-600">
								<div className="relative pl-9">
									<dt className="font-semibold text-gray-900 text-sm">
										<svg
											className="absolute left-0 top-1 h-5 w-5 text-sky-500"
											viewBox="0 0 20 20"
											fill="currentColor"
											aria-hidden="true"
										>
											<path
												fillRule="evenodd"
												d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z"
												clipRule="evenodd"
											/>
										</svg>
										Automatic live sync between Square and
										Woo.
									</dt>
									<dd className="">
										Optimize productivity and streamline
										store management with real-time
										inventory synchronization.
									</dd>
								</div>
								<div className="relative pl-9">
									<dt className="font-semibold text-gray-900 text-sm">
										<svg
											className="absolute left-0 top-1 h-5 w-5 text-sky-500"
											viewBox="0 0 20 20"
											fill="currentColor"
											aria-hidden="true"
										>
											<path
												fillRule="evenodd"
												d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z"
												clipRule="evenodd"
											/>
										</svg>
										Dynamic data import
									</dt>
									<dd>
										Take control over what data you would
										like to import.
									</dd>
								</div>
								<div className="relative pl-9">
									<dt className="font-semibold text-gray-900 text-sm">
										<svg
											className="absolute left-0 top-1 h-5 w-5 text-sky-500"
											viewBox="0 0 20 20"
											fill="currentColor"
											aria-hidden="true"
										>
											<path
												fillRule="evenodd"
												d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z"
												clipRule="evenodd"
											/>
										</svg>
										Variable products
									</dt>
									<dd>
										Seamlessly manage product variations
										within your inventory, ensuring you have
										complete control and flexibility over
										your Woo and Square products.
									</dd>
								</div>
								<div className="relative pl-9">
									<dt className="font-semibold text-gray-900 text-sm">
										<svg
											className="absolute left-0 top-1 h-5 w-5 text-sky-500"
											viewBox="0 0 20 20"
											fill="currentColor"
											aria-hidden="true"
										>
											<path
												fillRule="evenodd"
												d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z"
												clipRule="evenodd"
											/>
										</svg>
										Hierarchical Categories
									</dt>
									<dd>
										Seamlessly imports hierarchical
										categories directly to your website.
										Simplify the process of organizing and
										displaying your products online. By
										accurately mirroring the structured
										hierarchy of your square inventory
										system.
									</dd>
								</div>
								<div className="relative pl-9">
									<dt className="font-semibold text-gray-900 text-sm">
										<svg
											className="absolute left-0 top-1 h-5 w-5 text-sky-500"
											viewBox="0 0 20 20"
											fill="currentColor"
											aria-hidden="true"
										>
											<path
												fillRule="evenodd"
												d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z"
												clipRule="evenodd"
											/>
										</svg>
										Smart Image Import
									</dt>
									<dd>
										Easily enhance your product catalog with
										our image import feature. No duplicate
										images.
									</dd>
								</div>
								<div className="relative pl-9">
									<dt className="font-semibold text-gray-900 text-sm">
										<svg
											className="absolute left-0 top-1 h-5 w-5 text-sky-500"
											viewBox="0 0 20 20"
											fill="currentColor"
											aria-hidden="true"
										>
											<path
												fillRule="evenodd"
												d="M16.704 4.153a.75.75 0 01.143 1.052l-8 10.5a.75.75 0 01-1.127.075l-4.5-4.5a.75.75 0 011.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 011.05-.143z"
												clipRule="evenodd"
											/>
										</svg>
										Customer Support
									</dt>
									<dd>
										Access round-the-clock assistance from
										our dedicated support team. Get help
										whenever you need it to ensure a smooth
										and successful integration experience.
									</dd>
								</div>
							</dl>
						</div>
					</div>
				</div>
			</div>
		</div>
	);
}
