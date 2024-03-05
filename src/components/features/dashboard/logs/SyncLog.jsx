import { useEffect, useState } from "@wordpress/element";
import apiFetch from "@wordpress/api-fetch";
import moment from "moment";
import {
  CheckCircleIcon,
  ExclamationCircleIcon,
  InformationCircleIcon,
} from "@heroicons/react/20/solid";

import { ArrowsRightLeftIcon } from "@heroicons/react/24/outline";

const SyncLog = () => {
  const [logs, setLogs] = useState([]);

  useEffect(() => {
    const getLogs = async () => {
      const response = await apiFetch({
        path: "/sws/v1/logs",
        method: "GET",
      });

      if (response.logs) {
        // Filter out logs with the same id and sort them
        const filteredSortedLogs = response.logs
          .reduce((acc, current) => {
            const x = acc.find((item) => item.id === current.id);
            if (!x) {
              return acc.concat([current]);
            } else {
              return acc;
            }
          }, [])
          .sort((a, b) =>
            moment(a.timestamp, "YYYY-MM-DD HH:mm:ss").diff(
              moment(b.timestamp, "YYYY-MM-DD HH:mm:ss")
            )
          );
        console.log(filteredSortedLogs);
        setLogs(filteredSortedLogs);
      }
    };
    getLogs();
  }, []);

  const isValid = (jsonString) => {
    try {
      JSON.parse(jsonString);
      return true;
    } catch (e) {
      return false;
    }
  };

  return (
    <>
      <div className=" bg-white rounded-xl p-5 w-full">
        <h3 className="text-base font-semibold text-gray-900 mb-6 flex justify-start items-center gap-2">
          <ArrowsRightLeftIcon className="w-6 h-6" />
          Sync Feed
          <span className="text-xs text-gray-500 font-normal mt-[1px] -ml-1">
            {" "}
            - Shows last 50 logs
          </span>
        </h3>
        {logs.length < 1 && (
          <p>No data, starting import/syncing to view logs</p>
        )}
        <ul
          role="list"
          className="overflow-auto  max-h-[1042px] h-auto overflow-y-auto "
        >
          {logs.reverse().map((activityItem, activityItemIdx) => (
            <li key={activityItem.id}>
              <div className="relative pb-4">
                {activityItemIdx !== logs.length - 1 ? (
                  <span
                    className="absolute left-5 top-5 -ml-px h-full w-0.5 bg-gray-200"
                    aria-hidden="true"
                  />
                ) : null}
                <div className="relative flex items-start space-x-3">
                  <>
                    <div>
                      <div className="relative px-1">
                        <div className="flex h-8 w-8 items-center justify-center rounded-full bg-gray-100 ring-8 ring-white">
                          {activityItem.log_level === "success" ? (
                            <CheckCircleIcon
                              className="h-5 w-5 text-green-500"
                              aria-hidden="true"
                            />
                          ) : activityItem.log_level === "error" ||
                            activityItem.log_level === "failed" ? (
                            <ExclamationCircleIcon
                              className="h-5 w-5 text-red-500"
                              aria-hidden="true"
                            />
                          ) : (
                            <InformationCircleIcon
                              className="h-5 w-5 text-blue-500"
                              aria-hidden="true"
                            />
                          )}
                        </div>
                      </div>
                    </div>
                    <div className="min-w-0 flex-1 py-0">
                      <div className="text-sm text-gray-500">
                        <p className="whitespace-nowrap text-xs">
                          {moment(activityItem.timestamp) &&
                            moment(activityItem.timestamp).format(
                              "MMM DD HH:MM"
                            )}
                        </p>
                        <p className="mr-0.5">
                          {activityItem.message.length < 1 &&
                          activityItem.log_level === "failed"
                            ? "Unkown sync error"
                            : activityItem.message}
                        </p>
                        {isValid(activityItem.context) &&
                          JSON.parse(activityItem.context)["product_id"] &&
                          activityItem.log_level === "success" && (
                            <a
                              className="mr-0.5 text-xs mt-4 text-blue-600"
                              href={`/wp-admin/post.php?post=${
                                JSON.parse(activityItem.context)["product_id"]
                              }&action=edit`}
                              target="_blank"
                            >
                              View product
                            </a>
                          )}
                        {isValid(activityItem.context) &&
                          JSON.parse(activityItem.context)["error_message"] &&
                          activityItem.log_level === "error" && (
                            <p className="text-xs italic text-red-800">
                              {
                                JSON.parse(activityItem.context)[
                                  "error_message"
                                ]
                              }
                            </p>
                          )}
                      </div>
                    </div>
                  </>
                </div>
              </div>
            </li>
          ))}
        </ul>
      </div>
    </>
  );
};

export default SyncLog;
