import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {test} from 'vitest';
import {loadModule} from '../../testing/neosUiHost.js';

const address = aggregateId => JSON.stringify({
    contentRepositoryId: 'default', workspaceName: 'user-editor', dimensionSpacePoint: {language: 'en'}, aggregateId,
});

function storeNode(aggregateId, nodeType, parentAggregateId) {
    return {contextPath: address(aggregateId), identifier: aggregateId, nodeType, parent: address(parentAggregateId)};
}

test('a created node and its auto-created descendants get their properties generated', () => {
    const nodes = [
        storeNode('page', 'Neos.Demo:Document.Page', 'site'),
        storeNode('main', 'Neos.Neos:ContentCollection', 'page'),
        storeNode('existing-text', 'Neos.Demo:Content.Text', 'main'),
        storeNode('columns', 'Neos.Demo:Content.Columns', 'main'),
        storeNode('column0', 'Neos.Neos:ContentCollection', 'columns'),
        storeNode('column0-text', 'Neos.Demo:Content.Text', 'column0'),
        storeNode('column1', 'Neos.Neos:ContentCollection', 'columns'),
    ];
    const nodesByContextPath = Object.fromEntries(nodes.map(node => [node.contextPath, node]));
    const generated = [];

    const {createWatchNodeCreatedSaga} = loadModule(readFileSync(new URL('./NodeCreated.ts', import.meta.url), 'utf8'), {
        'redux-saga/effects': {takeEvery: (_type, worker) => ({worker})},
        '@neos-project/neos-ui-redux-store': {
            actionTypes: {ServerFeedback: {HANDLE_SERVER_FEEDBACK: 'HANDLE_SERVER_FEEDBACK'}},
            selectors: {CR: {Nodes: {nodesByContextPathSelector: () => nodesByContextPath}}},
        },
    });
    const globalRegistry = {
        get: key => ({
            '@neos-project/neos-ui-contentrepository': {get: () => ({properties: {title: {}}})},
            'NEOSidekick.AiAssistant': {get: () => ({
                evaluateNodeTypeConfigurationAndStartGeneration: (node, propertyName, _nodeType, parentNode) =>
                    generated.push([node.identifier, propertyName, parentNode?.identifier]),
            })},
        })[key],
    };

    const {worker} = createWatchNodeCreatedSaga(globalRegistry, {getState: () => ({})})().next().value;
    worker({payload: {feedbackEnvelope: {feedbacks: [
        {type: 'Neos.Neos.Ui:NodeCreated', payload: {contextPath: address('columns')}},
    ]}}}).next();

    assert.deepEqual(generated.sort(), [
        ['column0', 'title', 'columns'],
        ['column0-text', 'title', 'column0'],
        ['column1', 'title', 'columns'],
        ['columns', 'title', 'main'],
    ]);
});
