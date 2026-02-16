# Commercial Roadmap Tasks

## Stage 0 - Discovery
- [x] Review current plugin architecture and import flow
- [x] Identify extension points for file format support and mapping UI

## Stage 1 - Productization Foundation
- [x] Create task tracking file with granular checklist
- [x] Add versioning/bundling strategy for commercial release
- [x] Define licensing/update delivery approach

## Stage 2 - Multi-Format Import Core
- [x] Add source profile selector: `Rozetka XML` vs `Custom file`
- [x] Implement file type auto-detection
- [x] Add parser for `xml`
- [x] Add parser for `csv`
- [x] Add parser for `xlsx`
- [x] Add graceful handling for unsupported `xls` variants

## Stage 3 - Field Mapping
- [x] Analyze input file columns/fields before import
- [x] Add mapping UI (source -> target fields)
- [x] Add default mapping for Rozetka XML
- [x] Validate required mappings (at minimum SKU)

## Stage 4 - Selective Updates
- [x] Add checkboxes for update scope:
- [x] `price`
- [x] `regular_price`
- [x] `stock`
- [x] `name`
- [x] `description`
- [x] Apply selected scope in manual import
- [x] Apply selected scope in scheduled import

## Stage 5 - Create Missing Products
- [x] Add option `Create product when SKU not found`
- [x] Create simple product with mapped fields when enabled
- [x] Keep normal skip behavior when disabled

## Stage 6 - QA and Documentation
- [ ] Add/adjust tests for new parser/mapping behavior
- [x] Update CHANGELOG with implemented milestones
- [ ] Final regression pass on current XML workflow
