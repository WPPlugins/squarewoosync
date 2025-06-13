jQuery(document).ready(function ($) {
  var nonce = swsAjax.nonce;

  // =============== Export Button Logic ===============
  const exportBtn = $("#export_to_square_button");
  if (exportBtn.length) {
    const productId = exportBtn.data("product-id");

    // Create a container for error messages and place it right after the button
    const errorContainer = $("<div>", {
      id: "export-validation-errors",
      css: {
        color: "red",
        "margin-top": "10px",
      },
    });
    exportBtn.after(errorContainer);

    // Initially disable the button until validation completes
    exportBtn.prop("disabled", true).text("Checking...");

    // Validate the product on page load
    // We always validate the regular data, plus optional fields (images, categories) if checked
    var exportFields = [];
    $(".sws-export-field:checked").each(function () {
      exportFields.push($(this).val());
    });

    $.ajax({
      url: ajaxurl, // or swsAjax.ajaxurl if localized
      type: "POST",
      dataType: "json",
      data: {
        action: "check_export_validation",
        product_id: productId,
        nonce: nonce,
        export_fields: exportFields, // new param for dynamic validation
      },
      success: function (response) {
        if (response.success) {
          // Valid -> enable Export button
          exportBtn.prop("disabled", false).text("Export to Square");
        } else {
          // Not valid -> stay disabled, display reasons
          exportBtn.prop("disabled", true).text("Not Exportable");

          let reasonsHtml = "";
          if (
            response.data &&
            response.data.reasons &&
            Array.isArray(response.data.reasons)
          ) {
            reasonsHtml = "<ul>";
            response.data.reasons.forEach(function (reason) {
              reasonsHtml += "<li>" + reason + "</li>";
            });
            reasonsHtml += "</ul>";
          } else {
            reasonsHtml =
              "<p>" +
              (response.data && response.data.message
                ? response.data.message
                : "Product cannot be exported.") +
              "</p>";
          }
          errorContainer.html(reasonsHtml);
        }
      },
      error: function () {
        exportBtn.prop("disabled", true).text("Validation Error");
        $("#post").prepend(
          '<div class="notice notice-error is-dismissible"><p>Validation request failed unexpectedly.</p></div>'
        );
      },
    });

    // Re-validate on checkbox changes (optional but recommended),
    // so the user doesn't have to refresh to see updated validation:
    $(document).on("change", ".sws-export-field", function () {
      exportBtn.prop("disabled", true).text("Re-checking...");

      // Gather fields again
      let newExportFields = [];
      $(".sws-export-field:checked").each(function () {
        newExportFields.push($(this).val());
      });

      $.ajax({
        url: ajaxurl,
        type: "POST",
        dataType: "json",
        data: {
          action: "check_export_validation",
          product_id: productId,
          nonce: nonce,
          export_fields: newExportFields,
        },
        success: function (response) {
          if (response.success) {
            exportBtn.prop("disabled", false).text("Export to Square");
            errorContainer.empty();
          } else {
            exportBtn.prop("disabled", true).text("Not Exportable");

            let reasonsHtml = "";
            if (
              response.data &&
              response.data.reasons &&
              Array.isArray(response.data.reasons)
            ) {
              reasonsHtml = "<ul>";
              response.data.reasons.forEach(function (reason) {
                reasonsHtml += "<li>" + reason + "</li>";
              });
              reasonsHtml += "</ul>";
            } else {
              reasonsHtml =
                "<p>" +
                (response.data && response.data.message
                  ? response.data.message
                  : "Product cannot be exported.") +
                "</p>";
            }
            errorContainer.html(reasonsHtml);
          }
        },
        error: function () {
          exportBtn.prop("disabled", true).text("Validation Error");
          $("#post").prepend(
            '<div class="notice notice-error is-dismissible"><p>Validation request failed unexpectedly (checkbox changed).</p></div>'
          );
        },
      });
    });
  }

  // When the user clicks the export button
  $(document).on("click", "#export_to_square_button", function (event) {
    event.preventDefault();

    // Disable the button and change the text
    $(this).prop("disabled", true).text("Exporting...");

    var productId = $(this).data("product-id");

    // Gather the currently selected export fields
    var exportFields = [];
    $(".sws-export-field:checked").each(function () {
      exportFields.push($(this).val());
    });

    $.ajax({
      url: ajaxurl,
      type: "post",
      data: {
        action: "export_to_square",
        product_id: productId,
        nonce: nonce,
        export_fields: exportFields,
      },
      success: function (response) {
        var data = response;
        var noticeClass = data.success ? "notice-success" : "notice-error";
        var noticeHtml =
          '<div class="notice ' +
          noticeClass +
          ' is-dismissible"><p>' +
          data.data.message +
          "</p></div>";

        $("#post").prepend(noticeHtml);

        if (data.success) {
          $(".sws-notice")
            .text("Export completed!")
            .css("color", "rgb(0,180,0)");
          $("#export_to_square_button")
            .addClass("success-button")
            .text("Successfully Exported");
        } else {
          $("#export_to_square_button").prop("disabled", true).text("Failed");
        }
      },
      error: function () {
        $("#post").prepend(
          '<div class="notice notice-error is-dismissible"><p>Error occurred while exporting.</p></div>'
        );
        $("#export_to_square_button").prop("disabled", true).text("Failed");
      },
    });
  });

  // =============== Sync Button Logic (Already in your code) ===============
  // We’ll include the final version for completeness:

  $(document).on("click", "#sync_to_square_button", function (event) {
    event.preventDefault();
    $(this).prop("disabled", true).text("Updating...");

    var productId = $(this).data("product-id");

    // Collect sync checkboxes
    var syncFields = [];
    $(".sws-data-field:checked").each(function () {
      syncFields.push($(this).val());
    });

    $.ajax({
      url: ajaxurl,
      type: "POST",
      data: {
        action: "sync_to_square",
        product_id: productId,
        nonce: nonce,
        sync_fields: syncFields,
      },
      success: function (response) {
        var data = response;
        var noticeClass = data.success ? "notice-success" : "notice-error";
        var noticeHtml =
          '<div class="notice ' +
          noticeClass +
          ' is-dismissible"><p>' +
          data.data.message +
          "</p></div>";

        $("#post").prepend(noticeHtml);

        if (data.success) {
          $(".sws-notice")
            .text("Sync completed! Make some more changes to sync again.")
            .css("color", "rgb(0,180,0)");
          $("#sync_to_square_button")
            .addClass("success-button")
            .text("Successfully Updated");
        } else {
          $("#sync_to_square_button").prop("disabled", true).text("Failed");
        }
      },
      error: function () {
        $("#post").prepend(
          '<div class="notice notice-error is-dismissible"><p>Error occurred while syncing.</p></div>'
        );
        $("#sync_to_square_button").prop("disabled", true).text("Failed");
      },
    });
  });
});
