(function (window) {
  "use strict";

  var BurrowCpApp = {
    boot: function () {
      this.bindProjectRadios();
      this.bindSkipContinueForms();
      this.bindIntegrationChoices();
      this.bindFormConfig();
      this.bindCommerceConfig();
    },

    bindProjectRadios: function () {
      var form = document.querySelector("[data-burrow-project-form]");
      if (!form) {
        return;
      }

      var orgInput = form.querySelector('input[name="organizationId"]');
      var clientInput = form.querySelector('input[name="clientId"]');
      var radios = form.querySelectorAll('input[name="projectId"][data-organization-id]');
      var detail = form.querySelector("[data-burrow-project-detail]");
      var detailText = form.querySelector("[data-burrow-project-detail-text]");

      function escapeHtml(value) {
        return String(value)
          .replace(/&/g, "&amp;")
          .replace(/</g, "&lt;")
          .replace(/>/g, "&gt;")
          .replace(/"/g, "&quot;")
          .replace(/'/g, "&#39;");
      }

      function sync(radio) {
        if (!radio || !radio.checked) {
          return;
        }
        if (orgInput) {
          orgInput.value = radio.getAttribute("data-organization-id") || "";
        }
        if (clientInput) {
          clientInput.value = radio.getAttribute("data-client-id") || "";
        }

        if (detail && detailText) {
          var clientName = radio.getAttribute("data-client-name") || radio.getAttribute("data-client-id") || "";
          var projectId = radio.value || "";
          detail.hidden = !clientName && !projectId;
          detailText.innerHTML =
            "Client: <strong>" +
            escapeHtml(clientName || "—") +
            "</strong> · Project ID: <code>" +
            escapeHtml(projectId || "—") +
            "</code>";
        }
      }

      radios.forEach(function (radio) {
        radio.addEventListener("change", function () {
          sync(radio);
          radios.forEach(function (item) {
            var label = item.closest(".burrow-choice");
            if (label) {
              label.classList.toggle("is-selected", item.checked);
            }
          });
        });
        if (radio.checked) {
          sync(radio);
        }
      });
    },

    bindSkipContinueForms: function () {
      var form = document.querySelector("[data-burrow-skip-form]");
      if (!form) {
        return;
      }

      var skipLink = form.querySelector("[data-burrow-skip-continue]");
      var submitBtn = form.querySelector("[data-burrow-submit-continue]");
      if (!skipLink || !submitBtn) {
        return;
      }

      function snapshot(data) {
        var parts = [];
        data.forEach(function (value, key) {
          if (key === "csrf_token" || key === "wizard_nav" || key === "burrow_wizard_posted") {
            return;
          }
          parts.push(key + "=" + String(value));
        });
        parts.sort();
        return parts.join("&");
      }

      // Capture after project radio sync so prefilled values aren't "dirty".
      var baseline = snapshot(new FormData(form));

      function setDirty(dirty) {
        skipLink.hidden = dirty;
        submitBtn.hidden = !dirty;
        skipLink.classList.toggle("is-hidden", dirty);
        submitBtn.classList.toggle("is-hidden", !dirty);
      }

      setDirty(false);

      function syncMode() {
        setDirty(snapshot(new FormData(form)) !== baseline);
      }

      form.addEventListener("input", syncMode);
      form.addEventListener("change", syncMode);
    },

    bindIntegrationChoices: function () {
      var form = document.querySelector("[data-burrow-integrations-form]");
      if (!form) {
        return;
      }

      var hidden = form.querySelector("[data-burrow-integrations-value]");
      var boxes = form.querySelectorAll("[data-burrow-integration]");
      if (!hidden || !boxes.length) {
        return;
      }

      function syncHidden() {
        var selected = [];
        boxes.forEach(function (box) {
          var label = box.closest(".burrow-choice");
          if (label) {
            label.classList.toggle("is-selected", box.checked);
          }
          if (box.checked && !box.disabled) {
            selected.push(box.getAttribute("data-burrow-integration") || "");
          }
        });
        hidden.value = selected.filter(Boolean).join(",");
      }

      boxes.forEach(function (box) {
        box.addEventListener("change", syncHidden);
      });

      form.addEventListener("submit", function () {
        syncHidden();
      });

      syncHidden();
    },

    bindFormConfig: function () {
      var root = document.querySelector("[data-burrow-form-config]");
      if (!root) {
        return;
      }

      var picker = root.querySelector(".burrow-form-picker-select");
      var addBtn = root.querySelector(".burrow-form-add-btn");
      var submitBtn = root.querySelector(".burrow-form-submit-btn");
      var selectedList = root.querySelector(".burrow-form-selected-list");
      var selectedEmpty = root.querySelector(".burrow-form-selected-empty");
      var pickerSection = root.querySelector(".burrow-form-picker-section");
      var blocks = Array.prototype.slice.call(root.querySelectorAll(".burrow-form-integration-block"));

      function setControlDisabled(control, disabled) {
        if (!control) {
          return;
        }
        if (disabled) {
          control.setAttribute("disabled", "disabled");
        } else {
          control.removeAttribute("disabled");
        }
      }

      function optionForForm(formId) {
        if (!picker) {
          return null;
        }
        return picker.querySelector('option[data-form-id="' + String(formId) + '"]');
      }

      function syncBlockMode(block) {
        var selected = block.dataset.selected === "1";
        var modeInputs = Array.prototype.slice.call(block.querySelectorAll(".burrow-form-mode-radio"));
        var fieldCheckboxes = Array.prototype.slice.call(block.querySelectorAll(".burrow-form-field-checkbox"));
        var mappingControls = Array.prototype.slice.call(
          block.querySelectorAll(
            ".burrow-field-mapping-table-wrap input, .burrow-field-mapping-table-wrap select, .burrow-field-mapping-table-wrap textarea"
          )
        );
        var identityInputs = Array.prototype.slice.call(
          block.querySelectorAll(".burrow-form-external-id, .burrow-form-name-input")
        );

        modeInputs.forEach(function (input) {
          setControlDisabled(input, !selected);
        });
        identityInputs.forEach(function (input) {
          setControlDisabled(input, !selected);
        });

        if (!selected) {
          modeInputs.forEach(function (input) {
            input.checked = input.value === "count_only";
          });
          fieldCheckboxes.forEach(function (field) {
            field.checked = false;
          });
          mappingControls.forEach(function (control) {
            setControlDisabled(control, true);
          });
          Array.prototype.slice
            .call(block.querySelectorAll(".burrow-field-mapping-table-wrap tbody tr"))
            .forEach(function (row) {
              row.classList.add("is-disabled");
            });
          return;
        }

        var picked = modeInputs.filter(function (input) {
          return input.checked;
        })[0];
        var mode = picked ? picked.value : "count_only";
        var fieldsEnabled = mode === "custom_fields";
        if (!fieldsEnabled) {
          fieldCheckboxes.forEach(function (field) {
            field.checked = false;
          });
        }
        Array.prototype.slice
          .call(block.querySelectorAll(".burrow-field-mapping-table-wrap tbody tr"))
          .forEach(function (row) {
            row.classList.toggle("is-disabled", !fieldsEnabled);
          });
        mappingControls.forEach(function (control) {
          setControlDisabled(control, !fieldsEnabled);
        });
        block.classList.toggle("burrow-count-only-active", mode === "count_only");
      }

      function syncPickerState() {
        var available = picker
          ? Array.prototype.slice.call(picker.querySelectorAll("option[data-form-id]")).filter(function (option) {
              return !option.hidden;
            })
          : [];
        var selectedCount = blocks.filter(function (block) {
          return block.dataset.selected === "1";
        }).length;
        if (selectedEmpty) {
          selectedEmpty.hidden = selectedCount > 0;
        }
        if (pickerSection) {
          pickerSection.hidden = available.length === 0;
        }
        setControlDisabled(addBtn, available.length === 0);
        setControlDisabled(picker, available.length === 0);
        if (submitBtn && submitBtn.dataset.requireForm === "1") {
          setControlDisabled(submitBtn, selectedCount === 0);
        }
      }

      function setSelected(formId, selected) {
        var block = blocks.filter(function (item) {
          return item.dataset.formId === String(formId);
        })[0];
        var option = optionForForm(formId);
        if (!block) {
          return;
        }

        block.dataset.selected = selected ? "1" : "0";
        block.classList.toggle("is-unselected", !selected);

        if (option) {
          option.hidden = selected;
          option.disabled = selected;
        }

        if (selected) {
          var countOnly = block.querySelector('.burrow-form-mode-radio[value="count_only"]');
          if (countOnly) {
            countOnly.checked = true;
          }
          if (selectedList) {
            selectedList.appendChild(block);
          }
          if (pickerSection && !pickerSection.hidden && pickerSection.scrollIntoView) {
            pickerSection.scrollIntoView({ behavior: "smooth", block: "nearest" });
          }
        }

        if (picker && selected) {
          picker.value = "";
        }

        syncBlockMode(block);
        syncPickerState();
      }

      function addFromPicker() {
        if (!picker) {
          return;
        }
        var formId = picker.value;
        if (!formId) {
          picker.focus();
          return;
        }
        setSelected(formId, true);
      }

      blocks.forEach(function (block) {
        var modeInputs = Array.prototype.slice.call(block.querySelectorAll(".burrow-form-mode-radio"));
        var fields = Array.prototype.slice.call(block.querySelectorAll(".burrow-form-field-checkbox"));
        modeInputs.forEach(function (input) {
          input.addEventListener("change", function () {
            syncBlockMode(block);
          });
        });
        fields.forEach(function (field) {
          field.addEventListener("change", function () {
            syncBlockMode(block);
          });
        });
        var removeBtn = block.querySelector(".burrow-form-remove-btn");
        if (removeBtn) {
          removeBtn.addEventListener("click", function () {
            setSelected(block.dataset.formId, false);
          });
        }
        syncBlockMode(block);
      });

      if (selectedList) {
        blocks
          .filter(function (block) {
            return block.dataset.selected === "1";
          })
          .forEach(function (block) {
            selectedList.appendChild(block);
          });
      }

      if (addBtn) {
        addBtn.addEventListener("click", addFromPicker);
      }
      if (picker) {
        picker.addEventListener("keydown", function (event) {
          if (event.key === "Enter") {
            event.preventDefault();
            addFromPicker();
          }
        });
      }

      syncPickerState();

      root.addEventListener("submit", function (event) {
        for (var i = 0; i < blocks.length; i++) {
          var block = blocks[i];
          if (block.dataset.selected !== "1") {
            continue;
          }
          var formName = block.dataset.formName || "This form";
          var selectedMode = block.querySelector(".burrow-form-mode-radio:checked");
          var mode = selectedMode ? selectedMode.value : "count_only";
          if (mode !== "custom_fields") {
            continue;
          }
          var includedFields = Array.prototype.slice.call(block.querySelectorAll(".burrow-form-field-checkbox:checked"));
          if (!includedFields.length) {
            event.preventDefault();
            window.alert(formName + ": please include at least one field when using Custom fields mode.");
            return;
          }
          for (var j = 0; j < includedFields.length; j++) {
            var checkbox = includedFields[j];
            var row = checkbox.closest("tr");
            var targetSelect = row ? row.querySelector('select[name*="[target]"]') : null;
            if (targetSelect && !targetSelect.value) {
              event.preventDefault();
              window.alert(formName + ": please choose a target for each included field.");
              targetSelect.focus();
              return;
            }
            var canonicalInput = row ? row.querySelector('input[name*="[canonicalKey]"]') : null;
            if (canonicalInput && !String(canonicalInput.value || "").trim()) {
              event.preventDefault();
              window.alert(formName + ": please set a canonical key for each included field.");
              canonicalInput.focus();
              return;
            }
          }
        }
      });
    },

    bindCommerceConfig: function () {
      var root = document.querySelector("[data-burrow-commerce-config]");
      if (!root) {
        return;
      }

      var modeInputs = Array.prototype.slice.call(root.querySelectorAll(".burrow-commerce-mode-radio"));
      var funnelWrap = root.querySelector(".burrow-commerce-funnel");
      var funnelBox = root.querySelector(".burrow-commerce-funnel-checkbox");
      var modeCards = Array.prototype.slice.call(root.querySelectorAll(".burrow-commerce-mode-card"));
      var statusMapWrap = root.querySelector(".burrow-commerce-status-map");
      var statusMapBoxes = Array.prototype.slice.call(
        root.querySelectorAll('.burrow-status-map-checkboxes input[type="checkbox"]')
      );
      if (!modeInputs.length || !funnelWrap || !funnelBox) {
        return;
      }

      function currentMode() {
        var checked = modeInputs.filter(function (input) {
          return input.checked;
        })[0];
        return checked ? checked.value : "track";
      }

      function sync() {
        var mode = currentMode();
        modeCards.forEach(function (card) {
          var input = card.querySelector(".burrow-commerce-mode-radio");
          card.classList.toggle("is-selected", !!input && input.checked);
        });
        var enabled = mode !== "off";
        funnelWrap.classList.toggle("is-disabled", !enabled);
        if (statusMapWrap) {
          statusMapWrap.classList.toggle("is-disabled", !enabled);
        }
        if (!enabled) {
          funnelBox.checked = false;
          funnelBox.setAttribute("disabled", "disabled");
          statusMapBoxes.forEach(function (cb) {
            cb.setAttribute("disabled", "disabled");
          });
        } else {
          funnelBox.removeAttribute("disabled");
          statusMapBoxes.forEach(function (cb) {
            cb.removeAttribute("disabled");
          });
        }
      }

      modeInputs.forEach(function (input) {
        input.addEventListener("change", sync);
      });
      sync();
    },
  };

  window.BurrowCpApp = BurrowCpApp;
})(window);
